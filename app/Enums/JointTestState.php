<?php

namespace App\Enums;

enum JointTestState: string
{
    case Waiting = 'waiting';
    case Running = 'running';
    case Passed = 'passed';
    case Failed = 'failed';
}
