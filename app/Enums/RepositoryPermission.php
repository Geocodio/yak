<?php

namespace App\Enums;

/**
 * What a person may do in a repository on GitHub, as far as Yak needs to know.
 */
enum RepositoryPermission: string
{
    case Admin = 'admin';
    case Write = 'write';
    case Read = 'read';

    /**
     * @param  array<string, mixed>  $permissions  the `permissions` map that GitHub sends for a collaborator or a repository
     */
    public static function fromGitHub(array $permissions): ?self
    {
        return match (true) {
            ($permissions['admin'] ?? false) === true => self::Admin,
            ($permissions['maintain'] ?? false) === true, ($permissions['push'] ?? false) === true => self::Write,
            ($permissions['triage'] ?? false) === true, ($permissions['pull'] ?? false) === true => self::Read,
            default => null,
        };
    }

    public function canWrite(): bool
    {
        return $this !== self::Read;
    }
}
