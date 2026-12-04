<?php

namespace App\Enums;

/** Why a concern check could not give an answer. */
enum ConcernCheckFailure: string
{
    case NoFiles = 'no_files';
    case PatchMissing = 'patch_missing';
    case TooLarge = 'too_large';
    case ClassifierError = 'classifier_error';
    case UnexpectedAnswer = 'unexpected_answer';
}
