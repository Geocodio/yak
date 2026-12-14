<?php

namespace App\Enums;

enum GitHubVisibility: string
{
    case Public = 'public';
    case Private = 'private';
    case Internal = 'internal';
}
