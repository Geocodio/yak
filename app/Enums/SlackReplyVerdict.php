<?php

namespace App\Enums;

/**
 * What Yak does with a Slack reply: answer it, keep it as a remark for the team, or stop the work.
 */
enum SlackReplyVerdict: string
{
    case Respond = 'respond';
    case Silent = 'silent';
    case Stop = 'stop';
}
