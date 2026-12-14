<?php

namespace App\Services\Threads\PublicRepos;

use App\Events\RepositoryBecamePublic;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Repos\RepositoryTemplateDrift;

/**
 * The template of a repo that became public was built with private access. It is destroyed and set up again in a
 * limited sandbox; threads wait for that setup. A setup that is already running is not started twice. A repo that is
 * not active only loses the template, and no setup is waited for: the setup starts with the first use, as for a repo
 * without a template.
 */
class InvalidateTemplateOfPublicRepo
{
    public function __construct(private readonly RepositoryTemplateDrift $drift, private readonly IncusSandboxManager $sandbox) {}

    public function handle(RepositoryBecamePublic $event): void
    {
        if (! $event->repository->is_active) {
            $this->sandbox->invalidateTemplate($event->repository);
            $event->repository->update(['setup_status' => 'ready']);

            return;
        }

        $this->drift->invalidateAndSetUp($event->repository, 'repo became public');
    }
}
