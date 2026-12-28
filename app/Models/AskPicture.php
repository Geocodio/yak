<?php

namespace App\Models;

use Database\Factories\AskPictureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A drawing or a screenshot in an answer of Ask Yak. As private as the question it belongs to, so read it through
 * {@see User::askMessages()}.
 *
 * @property int $id
 * @property int $ask_message_id
 * @property bool $is_drawing Whether the body is the SVG text of a drawing. Otherwise it is a WebP image in base64.
 * @property string $title
 * @property int $width
 * @property int $height
 * @property string $body
 */
class AskPicture extends Model
{
    /** @use HasFactory<AskPictureFactory> */
    use HasFactory;

    /** Everything but the body, which is large. */
    public const array WITHOUT_BODY = ['id', 'ask_message_id', 'is_drawing', 'title', 'width', 'height'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_drawing' => 'boolean', 'title' => 'encrypted', 'width' => 'integer', 'height' => 'integer', 'body' => 'encrypted'];
    }

    /** @return BelongsTo<AskMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(AskMessage::class, 'ask_message_id');
    }

    public function contents(): string
    {
        return $this->is_drawing ? $this->body : (string) base64_decode($this->body, true);
    }
}
