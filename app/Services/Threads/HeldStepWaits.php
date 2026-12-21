<?php

namespace App\Services\Threads;

/**
 * The thread is idle, but a held step waits for its answer: only that answer starts a turn.
 */
class HeldStepWaits extends ThreadBusy {}
