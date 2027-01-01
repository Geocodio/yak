<?php

namespace App\Enums;

enum ThreadBlockReason: string
{
    case AccountInvalid = 'account_invalid';
    case AccountExpired = 'account_expired';
    case UsageLimit = 'usage_limit';
    case WaitingForAccount = 'waiting_for_account';
    case WaitingForSandbox = 'waiting_for_sandbox';
    case CredentialExposure = 'credential_exposure';
    case RestoreFailed = 'restore_failed';
    case WaitingForRepository = 'waiting_for_repository';
    case RepositorySetupFailed = 'repository_setup_failed';
    case RepositoryBecamePublic = 'repository_became_public';
    /** The server of the sandbox gives no answer. The thread goes on when it does, or in a new sandbox on another server. */
    case ServerUnreachable = 'server_unreachable';
}
