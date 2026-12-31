<?php

use App\Support\QuestionAttachments;

it('reads a reference to a shared file by its name', function (): void {
    expect(QuestionAttachments::references('Look ![A](.yak-artifacts/shared/a.png)'))->toBe([['alt' => 'A', 'name' => 'a.png']]);
});
