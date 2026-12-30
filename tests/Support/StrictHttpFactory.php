<?php

namespace Tests\Support;

use ArrayObject;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;

/**
 * Blocks requests without a fake answer, and remembers them: code that catches every error would hide the block from the test.
 */
class StrictHttpFactory extends Factory
{
    protected $preventStrayRequests = true;

    /** @var ArrayObject<int, string> */
    public ArrayObject $unanswered;

    public function __construct()
    {
        parent::__construct(app('events'));
        $this->unanswered = new ArrayObject;
    }

    protected function newPendingRequest(): PendingRequest
    {
        $request = new class($this, $this->globalMiddleware) extends PendingRequest
        {
            /** @var ArrayObject<int, string> */
            public ArrayObject $unanswered;

            public function isAllowedRequestUrl($url): bool
            {
                $isAllowed = parent::isAllowedRequestUrl($url);
                if (! $isAllowed) {
                    $this->unanswered->append($url);
                }

                return $isAllowed;
            }
        };
        $request->unanswered = $this->unanswered;

        return $request->withOptions(value($this->globalOptions));
    }
}
