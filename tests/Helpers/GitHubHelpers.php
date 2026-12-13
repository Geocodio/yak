<?php

use App\Models\User;

const TEST_GITHUB_PERSON_ID = 1001;

/** A Yak user linked to the GitHub account that webhook fixtures name as the person. */
function linkGitHubPerson(int $githubId = TEST_GITHUB_PERSON_ID, string $login = 'test-person'): User
{
    return User::factory()->create(['name' => 'Test person', 'github_id' => $githubId, 'github_login' => $login]);
}
