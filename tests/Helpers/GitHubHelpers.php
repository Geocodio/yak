<?php

use App\Models\GitHubInstallationToken;
use App\Models\User;
use Illuminate\Support\Facades\Http;

const TEST_GITHUB_PERSON_ID = 1001;

/** A private key to sign GitHub App requests with. A new one takes about 150 ms, so all tests of a process share it. */
function testRsaKey(): string
{
    static $privateKey = null;

    if ($privateKey === null) {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);
    }

    return $privateKey;
}

/** A Yak user linked to the GitHub account that webhook fixtures name as the person. */
function linkGitHubPerson(int $githubId = TEST_GITHUB_PERSON_ID, string $login = 'test-person'): User
{
    return User::factory()->create(['name' => 'Test person', 'github_id' => $githubId, 'github_login' => $login]);
}

/** Makes GitHub report `$sha` as the head of the branch, with no other workflow running, so a check result for that commit counts. */
function confirmBranchHead(string $repository, string $branch, string $sha): void
{
    config()->set('yak.channels.github.installation_id', 12345);
    GitHubInstallationToken::query()->firstOrCreate(['installation_id' => 12345], ['token' => 'ghs_fake', 'expires_at' => now()->addHour()]);
    Http::fake([
        "https://api.github.com/repos/{$repository}/branches/*" => Http::response(['commit' => ['sha' => $sha]]),
        "https://api.github.com/repos/{$repository}/commits/*/check-suites*" => Http::response(['check_suites' => []]),
        "https://api.github.com/repos/{$repository}/actions/runs?branch=*" => Http::response(['workflow_runs' => []]),
    ]);
}
