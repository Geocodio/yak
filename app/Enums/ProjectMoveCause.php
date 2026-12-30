<?php

namespace App\Enums;

/**
 * Why a thread joined, changed or left a project.
 */
enum ProjectMoveCause: string
{
    /** A person moved the thread in Yak. */
    case Person = 'person';

    /** Its issue is in another Linear project now. */
    case Linear = 'linear';

    /** Somebody linked the project to a Linear project that holds the issue of the thread. */
    case Link = 'link';

    /** "Make this thread a project". */
    case Make = 'make';
}
