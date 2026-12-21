<?php

use App\Support\Numstat;

it('names a renamed file by its new path and gives no counts for a binary one', function (): void {
    expect(Numstat::parse("3\t1\tapp/Foo.php\0" . "2\t0\t\0app/Old.php\0app/New.php\0" . "-\t-\tpublic/logo.png\0"))
        ->toBe(['app/Foo.php' => [3, 1], 'app/New.php' => [2, 0], 'public/logo.png' => [null, null]]);
});
