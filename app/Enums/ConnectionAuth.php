<?php

namespace App\Enums;

enum ConnectionAuth: string
{
    case None = 'none';
    case Token = 'token';
    case Oauth = 'oauth';
}
