<?php

namespace App\Enums;

enum NoteSurface: string
{
    case Code = 'code';
    case SharedFile = 'shared_file';
    case App = 'app';
    case ApiResponse = 'api_response';
}
