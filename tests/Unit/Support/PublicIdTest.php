<?php

use App\Support\PublicId;

it('generates eight lowercase Crockford base32 characters from the whole alphabet, never all digits', function () {
    $ids = array_map(fn (): string => PublicId::generate(), range(1, 500));

    expect(preg_grep('/^(?![0-9]+$)[0-9a-hjkmnp-tv-z]{8}$/D', $ids, PREG_GREP_INVERT))->toBe([])
        ->and(count_chars(implode('', $ids), 3))->toBe(PublicId::ALPHABET);
});
