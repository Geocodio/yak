@if ($isWrongRecipient)
Yak didn't act on "{!! $subjectLine !!}" because it went to {!! $sentTo !!}. Yak only reads email sent to {!! $inboundAddress !!}.

Forward it to {!! $inboundAddress !!} and Yak will start on it.
@else
Yak got an email from {!! $senderEmail !!} but could not verify that you sent it, so it did nothing.

If you sent it, check two things and send it again:
- Yak is in To or Cc, not Bcc. Yak needs its address in a signed header.
- Your mail provider signs your outgoing mail (DKIM) for your domain.

If you didn't send it, someone may have used your address. Yak ignored the email and nothing else happened.
@endif

Replies to this email aren't read.
