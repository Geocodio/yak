<?php

namespace App\Services\Ask;

use RuntimeException;

/** Why a picture cannot go into an answer, as a sentence for Claude. */
class PictureRefused extends RuntimeException {}
