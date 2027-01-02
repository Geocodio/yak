<?php

namespace App\Services\Ask;

use App\Mcp\ThreadReadAccess;
use App\Models\Artifact;
use App\Models\AskMessage;
use App\Models\AskPicture;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\SvgLogoValidator;
use App\Support\SecretRedactor;
use DOMDocument;
use DOMElement;
use GdImage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The pictures Claude puts in an answer: a drawing it makes, a file of the person's sandbox, or a screenshot that a
 * thread took. A screenshot is drawn again here, so only its pixels are kept.
 */
class AskPictures
{
    /** Larger files are never read into memory. */
    public const int MAX_BYTES = 12_000_000;

    private const int MAX_PIXELS = 25_000_000;

    private const int MAX_PER_QUESTION = 8;

    private const int MAX_DRAWING_CHARACTERS = 60_000;

    /** What a drawing is made of; mirrored by `resources/js/ask/pictures.ts`. Nothing here moves, runs or leads somewhere. */
    private const array ELEMENTS = ['svg', 'g', 'defs', 'symbol', 'use', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textPath', 'marker', 'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern', 'title', 'desc', 'style', 'filter', 'feGaussianBlur', 'feOffset', 'feMerge', 'feMergeNode', 'feDropShadow'];

    private const int WIDTH = 1600;

    /** WebP holds no more. */
    private const int HEIGHT = 16_383;

    /** What Claude looks at. It takes no image with a longer side. */
    private const int WIDTH_FOR_CLAUDE = 1000;

    private const int HEIGHT_FOR_CLAUDE = 8_000;

    /** For a file of the person, which can hold small text. */
    private const int FILE_SIZE_FOR_CLAUDE = 1568;

    public function __construct(private readonly SvgLogoValidator $svg, private readonly ConnectionSensitivity $sensitivity) {}

    /**
     * @throws PictureRefused
     */
    public function keepDrawing(AskMessage $message, string $title, string $svg): AskPicture
    {
        $svg = trim((string) preg_replace('/^\s*(<\?xml[^>]*>\s*)?/', '', $svg));

        if (mb_strlen($svg) > self::MAX_DRAWING_CHARACTERS) {
            throw new PictureRefused('The drawing is too large. Draw less.');
        }

        if (! $this->svg->isSafe($svg)) {
            throw new PictureRefused('The drawing is not valid. Send one well-formed <svg> with xmlns, without scripts, foreignObject or links.');
        }

        foreach ($this->elementsOf($svg) as $element) {
            if ($element->namespaceURI !== 'http://www.w3.org/2000/svg' || ! in_array($element->localName, self::ELEMENTS, true)) {
                throw new PictureRefused("A drawing cannot have <{$element->nodeName}>. Use shapes, paths and text, with xmlns=\"http://www.w3.org/2000/svg\".");
            }
        }

        if (preg_match('/<svg\b[^>]*\bviewBox\s*=\s*["\']\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)\s*["\']/', $svg, $box) !== 1 || (float) $box[1] < 1 || (float) $box[2] < 1) {
            throw new PictureRefused('The drawing needs a viewBox, such as viewBox="0 0 640 260".');
        }

        return $this->keep($message, $title, true, (int) round((float) $box[1]), (int) round((float) $box[2]), SecretRedactor::redact($svg));
    }

    /**
     * @return array{0: AskPicture, 1: string} the picture, and a smaller copy for Claude to look at
     *
     * @throws PictureRefused
     */
    public function keepImage(AskMessage $message, string $title, string $bytes): array
    {
        $kept = $this->atMost($this->unpack($bytes), self::WIDTH, self::HEIGHT);
        $picture = $this->keep($message, $title, false, imagesx($kept), imagesy($kept), base64_encode($this->webp($kept, 86)));

        return [$picture, $this->webp($this->atMost($kept, self::WIDTH_FOR_CLAUDE, self::HEIGHT_FOR_CLAUDE), 70)];
    }

    /**
     * A copy of an image that Claude can look at. Nothing is kept.
     *
     * @throws PictureRefused
     */
    public function forClaude(string $bytes): string
    {
        return $this->webp($this->atMost($this->unpack($bytes), self::FILE_SIZE_FOR_CLAUDE, self::FILE_SIZE_FOR_CLAUDE), 80);
    }

    /**
     * @throws PictureRefused
     */
    private function unpack(string $bytes): GdImage
    {
        $size = strlen($bytes) > self::MAX_BYTES ? false : @getimagesizefromstring($bytes);

        // Checked before the pixels are unpacked, because a small file can hold a huge image.
        if ($size === false || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new PictureRefused('This is not a PNG, JPEG, WebP or GIF image of a normal size.');
        }

        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            throw new PictureRefused('This image is broken.');
        }

        return $size[2] === IMAGETYPE_JPEG ? $this->upright($image, $bytes) : $image;
    }

    /** A phone stores a photo as its sensor saw it, with a note how to turn it. GD ignores that note, and the copy does not have it. */
    private function upright(GdImage $image, string $bytes): GdImage
    {
        $stream = fopen('php://memory', 'r+b') ?: throw new RuntimeException('The image could not be read');
        fwrite($stream, $bytes);
        rewind($stream);
        $orientation = (@exif_read_data($stream) ?: [])['Orientation'] ?? 1;
        fclose($stream);

        // Counterclockwise, as GD turns.
        $degrees = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        $turned = $degrees === 0 ? $image : imagerotate($image, $degrees, 0);

        if ($turned === false) {
            throw new RuntimeException('The image could not be turned');
        }

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($turned, IMG_FLIP_HORIZONTAL);
        }

        return $turned;
    }

    /**
     * The screenshots of a thread that its readers see, newest first. The caller checked that the person may read the thread.
     *
     * @return Collection<int, Artifact>
     */
    public function ofThread(Thread $thread, int $limit = 12): Collection
    {
        return Artifact::query()
            ->whereIn('yak_task_id', YakTask::query()->withoutGlobalScopes()->where('thread_id', $thread->id)->select('id'))
            ->where(fn ($pictures) => $pictures
                ->where(fn ($screenshots) => $screenshots->where('type', 'screenshot')->where(fn ($role) => $role->whereNull('role')->orWhereNotIn('role', [...Artifact::RENDER_INPUT_ROLES, Artifact::SHARED_ROLE, 'preview', 'thumbnail', 'pr-image'])))
                ->orWhere(fn ($shared) => $shared->where('role', Artifact::SHARED_ROLE)->where(fn ($name) => $name->whereLike('filename', '%.png')->orWhereLike('filename', '%.jpg')->orWhereLike('filename', '%.webp'))))
            ->latest('id')->limit($limit)->get();
    }

    /**
     * The file of a screenshot that a thread took, when the person may read that thread.
     *
     * @throws PictureRefused
     */
    public function fromThread(User $person, AskMessage $message, int $artifactId): string
    {
        $artifact = Artifact::query()->find($artifactId);
        $thread = $artifact === null ? null : Thread::query()->withoutGlobalScopes()->whereIn('id', YakTask::query()->withoutGlobalScopes()->whereKey($artifact->yak_task_id)->select('thread_id'))->first();

        if ($artifact === null || $thread === null || ! ThreadReadAccess::mayRead($person, null, $thread) || ! $this->ofThread($thread, 200)->contains($artifact)) {
            throw new PictureRefused('There is no screenshot with this number that the person may see.');
        }

        $disk = Storage::disk('artifacts');

        if (! $disk->exists((string) $artifact->disk_path) || $disk->size((string) $artifact->disk_path) > self::MAX_BYTES) {
            throw new PictureRefused('The file of this screenshot is gone or too large.');
        }

        $message->addSensitiveConnections($this->sensitivity->sensitiveUsesOf($thread)->map(fn (Connection $connection): int => $connection->id));
        $message->addRepositoriesOf($thread);

        return (string) $disk->get((string) $artifact->disk_path);
    }

    /** The line that shows the picture where Claude writes it. */
    public static function line(AskPicture $picture): string
    {
        return "![{$picture->title}](/ask/pictures/{$picture->id})";
    }

    /**
     * @throws PictureRefused
     */
    private function keep(AskMessage $message, string $title, bool $isDrawing, int $width, int $height, string $body): AskPicture
    {
        if ($message->pictures()->count() >= self::MAX_PER_QUESTION) {
            throw new PictureRefused('This answer has enough pictures. Use the ones that are there.');
        }

        // Without the signs that would end the line of the picture in Markdown.
        $title = mb_substr(trim((string) preg_replace('/[\[\]()\\\\`*_<>\s]+/u', ' ', SecretRedactor::redact($title))), 0, 120);

        return $message->pictures()->create(['is_drawing' => $isDrawing, 'title' => $title === '' ? 'Picture' : $title, 'width' => $width, 'height' => $height, 'body' => $body]);
    }

    /** @return list<DOMElement> */
    private function elementsOf(string $svg): array
    {
        $document = new DOMDocument;
        $document->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return array_values(iterator_to_array($document->getElementsByTagName('*')));
    }

    private function atMost(GdImage $image, int $width, int $height): GdImage
    {
        imagepalettetotruecolor($image);
        $scale = min(1, $width / imagesx($image), $height / imagesy($image));
        $smaller = $scale === 1 ? $image : imagescale($image, max(1, (int) floor(imagesx($image) * $scale)), max(1, (int) floor(imagesy($image) * $scale)));

        return $smaller === false ? throw new RuntimeException('The image could not be made smaller') : $smaller;
    }

    private function webp(GdImage $image, int $quality): string
    {
        imagesavealpha($image, true);
        ob_start();
        imagewebp($image, null, $quality);

        return (string) ob_get_clean();
    }
}
