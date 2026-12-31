<?php

use App\Listeners\HoldJobsUntilOldWorkersStop;
use Symfony\Component\Yaml\Yaml;

$tasks = fn (): array => collect(Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/tasks/main.yml'))->flatMap(fn (array $task): array => [$task, ...($task['block'] ?? [])])->all();
$workerTasks = fn (): array => Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/tasks/worker.yml');

$indexOf = function (array $tasks, string $name): int {
    foreach ($tasks as $index => $task) {
        if (($task['name'] ?? null) === $name) {
            return $index;
        }
    }

    throw new RuntimeException("No task named {$name}");
};

it('migrates from the new image before any container of the release starts', function () use ($tasks, $indexOf) {
    $all = $tasks();
    $migrate = $all[$indexOf($all, 'Migrate the database from the new image')];
    $container = $migrate['community.docker.docker_container'];

    expect($container['command'])->toBe('migrate')
        ->and($container['detach'])->toBeFalse()
        ->and($container['cleanup'])->toBeTrue()
        ->and($migrate['failed_when'])->toContain('status')
        ->and($indexOf($all, 'Migrate the database from the new image'))->toBeLessThan($indexOf($all, 'Start the worker container of this release'))
        ->and($indexOf($all, 'Migrate the database from the new image'))->toBeLessThan($indexOf($all, 'Run Yak container'));
});

it('drains only when moving off the all-in-one container or when asked to', function () use ($tasks, $indexOf) {
    $all = $tasks();
    $drain = $all[$indexOf($all, 'Drain running tasks before the Yak container is replaced')];
    $defaults = Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/defaults/main.yml');

    expect(json_encode($drain['when']))->toContain('yak_is_transition or yak_drain_before_deploy')
        ->and($defaults['yak_drain_before_deploy'])->toBeFalse()
        ->and(json_encode($all[$indexOf($all, 'Work out whether the existing Yak container runs every process')]))
        ->toContain('Config.Cmd')->toContain('supervisord');
});

it('names the worker container after the release and publishes no ports', function () use ($workerTasks) {
    $container = $workerTasks()[0]['community.docker.docker_container'];
    $defaults = Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/defaults/main.yml');

    expect($defaults['yak_worker_container_name'])->toContain('yak-workers-')->toContain('yak_release_short')
        ->and($defaults['yak_release_short'])->toContain('[:12]')
        ->and($container['name'])->toBe('{{ yak_worker_container_name }}')
        ->and($container['command'])->toBe('worker')
        ->and($container)->not->toHaveKey('ports')
        ->and($container['restart_policy'])->toBe('unless-stopped')
        ->and($container['stop_timeout'])->toBe(3600)
        ->and(collect($container['networks'])->firstWhere('name', '{{ yak_app_network_name }}'))
        ->toMatchArray(['ipv4_address' => '{{ yak_worker_address }}', 'gw_priority' => 10]);
});

it('runs the web container with the port and a short stop timeout', function () use ($tasks, $indexOf) {
    $all = $tasks();
    $container = $all[$indexOf($all, 'Run Yak container')]['community.docker.docker_container'];

    expect($container['name'])->toBe('{{ yak_container_name }}')
        ->and($container['command'])->toBe('web')
        ->and($container['ports'])->toBe(['127.0.0.1:8080:80'])
        ->and($container['recreate'])->toBeTrue()
        ->and($container['stop_timeout'])->toBe(60);
});

it('stops the workers of a previous release once the new ones are checked, and only then lets the new ones take jobs', function () use ($tasks, $workerTasks, $indexOf) {
    $all = $tasks();
    $worker = $workerTasks();
    $update = $indexOf($worker, 'Stop restarting the retiring worker containers');
    $kill = $indexOf($worker, 'Ask the retiring worker containers to stop after their current job');
    $release = $indexOf($worker, 'Let the workers of this release take jobs');

    expect($worker[$update]['ansible.builtin.command']['cmd'])->toContain('docker update --restart=no')
        ->and($worker[$kill]['ansible.builtin.command']['cmd'])->toContain('docker kill --signal=TERM')
        ->and($worker[$kill]['failed_when'])->toContain('is not running')
        ->and($worker[$release]['ansible.builtin.command']['cmd'])->toBe('docker exec {{ yak_worker_container_name }} rm -f /etc/yak-holds-jobs')
        ->and($worker[0]['community.docker.docker_container']['env']['YAK_HOLD_JOBS'])->toBe('true')
        ->and([$indexOf($worker, 'Check the workers of this release before any other worker stops'), $update, $kill, $release])->toBe([1, 2, 3, 5])
        ->and($indexOf($all, 'Find running worker containers of other releases'))->toBeLessThan($indexOf($all, 'Start the worker container of this release'))
        ->and(json_encode($all[$indexOf($all, 'Collect the worker containers to retire')]))->toContain('yak_worker_container_name');
});

it('waits for a free worker address, and fails without one, before it changes anything', function () use ($tasks, $indexOf) {
    $all = $tasks();
    $choose = $all[$indexOf($all, 'Choose the address of this release\'s worker container')];
    $wait = $all[$indexOf($all, 'Wait for a free worker address')];
    $failIndex = $indexOf($all, 'Fail when no worker address came free');
    $defaults = Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/defaults/main.yml');

    expect(json_encode($choose))->toContain('difference')->toContain('yak_worker_addresses')
        ->toContain('yak_current_worker_info')
        ->and($all[$failIndex]['when'])->toContain('yak_worker_address | length == 0')
        ->and($wait['until'])->toContain('yak_worker_addresses')->toContain('yak_worker_container_name')
        ->and($wait['retries'])->toContain('yak_worker_address_wait_retries')
        ->and($defaults['yak_worker_address_wait_retries'])->toBe(240)
        ->and($indexOf($all, 'Ensure the Yak app network exists'))->toBeLessThan($indexOf($all, 'Wait for a free worker address'))
        ->and($indexOf($all, 'Wait for a free worker address'))->toBeLessThan($failIndex)
        ->and($failIndex)->toBeLessThan($indexOf($all, 'Drain running tasks before the Yak container is replaced'))
        ->and($failIndex)->toBeLessThan($indexOf($all, 'Migrate the database from the new image'));
});

it('stops the workers a cut-off deploy left beside the current ones before it waits for an address', function () use ($tasks, $indexOf) {
    $all = $tasks();
    $stop = $indexOf($all, 'Ask every other worker container to stop after its current job');

    expect(json_encode($all[$indexOf($all, 'Choose the worker container that keeps working during this deploy')]))->toContain('unless-stopped')->toContain('last')
        ->and($all[$stop]['loop'])->toContain("reject('equalto', yak_kept_worker)")->toContain('docker update --restart=no')->toContain('docker kill --signal=TERM')
        ->and($all[$stop]['when'])->toBe(['yak_kept_worker | length > 0', 'yak_worker_container_name not in yak_workers_before_deploy.stdout_lines'])
        ->and($stop)->toBeLessThan($indexOf($all, 'Wait for a free worker address'));
});

it('sets aside a worker container of the same release that no longer takes jobs, so it is never taken for the new one', function (string $state, bool $isSetAside) use ($tasks, $indexOf) {
    $all = $tasks();
    $setAside = $indexOf($all, 'Set aside this release\'s worker container that stops or has exited');
    preg_match("/^yak_own_worker\\.stdout is match\\('(.+)'\\)$/", $all[$setAside]['when'], $match);

    expect($all[$setAside]['ansible.builtin.command']['cmd'])->toStartWith('docker rename {{ yak_worker_container_name }} {{ yak_worker_container_name }}-')
        ->and($setAside)->toBeLessThan($indexOf($all, 'List the running worker containers, newest first'))
        // What the inspect before it prints: running, restart policy and id.
        ->and(preg_match("~^(?:{$match[1]})~", $state) === 1)->toBe($isSetAside);
})->with([
    'told to stop, on its last job' => ['true no 9679fab378fe', true],
    'exited after it was told to stop' => ['false no 9679fab378fe', true],
    'stopped by hand' => ['false unless-stopped 9679fab378fe', true],
    'working' => ['true unless-stopped 9679fab378fe', false],
    'none yet' => ['', false],
]);

it('checks that the new queue workers run, and takes their container out of service when they do not', function () use ($workerTasks) {
    $check = $workerTasks()[1];
    $workersRun = collect($check['block'])->firstWhere('name', 'Wait until the queue workers of this release run');
    [$retire, $resume, $fail] = $check['rescue'];

    expect($workersRun['until'])->toContain('queue:work')
        ->and($workersRun['ansible.builtin.command']['cmd'])->toContain('docker top {{ yak_worker_container_name }}')
        ->and($retire['loop'])->toBe(['docker update --restart=no', 'docker kill --signal=TERM'])
        ->and($retire['when'])->toBe('yak_retiring_workers | length > 0')
        ->and($resume['loop'])->toBe(['yak:resume', 'yak:resume-interrupted-tasks'])
        ->and($resume['when'])->toBe('yak_is_transition or yak_drain_before_deploy')
        ->and($fail)->toHaveKey('ansible.builtin.fail');
});

it('takes a worker for running only once it has lived for ten seconds', function (string $process, bool $isRunning) use ($workerTasks) {
    $until = collect($workerTasks()[1]['block'])->firstWhere('name', 'Wait until the queue workers of this release run')['until'];
    preg_match("/ is search\\('(.+)'\\)$/", $until, $match);
    // Jinja reads a doubled backslash in its string as one.
    $pattern = '~' . str_replace('\\\\', '\\', $match[1]) . '~';

    // What `docker top <container> -eo pid,etimes,args` prints.
    $output = "PID                 ELAPSED             COMMAND\n105974              103                 cbox-init\n{$process}\n107329              0                   sleep 1";

    expect(preg_match($pattern, $output) === 1)->toBe($isRunning);
})->with([
    'ten seconds' => ['106001              10                  php /app/artisan queue:work redis --queue=default --timeout=30', true],
    'an hour' => ['106001              3600                php /app/artisan queue:work redis --queue=yak-claude', true],
    'just started again' => ['106001              9                   php /app/artisan queue:work redis --queue=default', false],
    'only its wrapper' => ['106001              40                  /bin/bash /usr/local/bin/run-logged --worker default-worker.log - php /app/artisan queue:work redis', false],
    'the entrypoint' => ['106001              40                  php artisan route:cache --no-interaction', false],
]);

it('starts the worker container before the web container, except when moving off the all-in-one container', function () use ($tasks, $indexOf) {
    $all = $tasks();
    $before = $indexOf($all, 'Start the worker container of this release');
    $web = $indexOf($all, 'Run Yak container');
    $after = $indexOf($all, 'Start the worker container of this release after the all-in-one container is gone');

    expect($all[$before]['when'])->toBe('not yak_is_transition')
        ->and($all[$after]['when'])->toBe('yak_is_transition')
        ->and($before)->toBeLessThan($web)
        ->and($after)->toBeGreaterThan($web)
        ->and($after)->toBeGreaterThan($indexOf($all, 'Assert the Yak container reaches the auth proxy from its yak-app address'));
});

it('hands orphaned jobs back only beside no other worker container, while the workers of this one still wait with their first job', function () use ($workerTasks, $indexOf) {
    $all = $workerTasks();
    $handBack = $indexOf($all, 'Hand back the jobs that killed workers left');
    preg_match('/-mmin -(\d+) /', $all[$handBack]['ansible.builtin.command']['cmd'], $minutes);
    $limit = (new ReflectionClassConstant(HoldJobsUntilOldWorkersStop::class, 'LIMIT_SECONDS'))->getValue();

    expect($all[$handBack]['ansible.builtin.command']['cmd'])->toContain('$(find /etc/yak-holds-jobs -mmin')->toContain('|| php /app/artisan yak:queue:requeue-orphans')
        // The workers take jobs on their own after the limit, so the file has to be younger than that.
        ->and((int) $minutes[1] * 60)->toBeLessThan($limit)
        ->and($all[$handBack]['when'])->toBe('yak_is_transition or yak_retiring_workers | length == 0')
        // A value that differs between two deploys of one release would make Docker replace the running workers.
        ->and($all[0]['community.docker.docker_container']['env'])->toHaveKeys(['YAK_HOLD_JOBS', 'REVERB_HOST', 'REVERB_PORT'])->toHaveCount(3)
        ->and($handBack)->toBeLessThan($indexOf($all, 'Let the workers of this release take jobs'));
});

it('sends live updates from the workers through nginx in the web container, where Reverb runs', function () use ($workerTasks) {
    $env = $workerTasks()[0]['community.docker.docker_container']['env'];
    $nginx = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/nginx-locations.conf');

    expect($env['REVERB_HOST'])->toBe('{{ yak_container_name }}')
        ->and($env['REVERB_PORT'])->toBe('80')
        ->and($nginx)->toMatch('~location /apps/ \{\s+proxy_pass http://127\.0\.0\.1:8080;~');
});

it('asserts the worker container reaches the auth proxy from its own address', function () use ($workerTasks) {
    $check = collect($workerTasks()[1]['block'])->firstWhere('name', 'Assert the Yak worker container reaches the auth proxy from its yak-app address');

    expect(json_encode($check))->toContain('ip -4 route get')->toContain('yak_worker_address');
});

it('removes exited worker containers before pruning images', function () use ($tasks, $indexOf) {
    $all = $tasks();
    $find = $all[$indexOf($all, 'Find exited worker containers')]['ansible.builtin.command']['cmd'];

    expect($find)->toContain('status=exited')->toContain('status=created')
        ->and($all[$indexOf($all, 'Remove exited worker containers')]['ansible.builtin.command']['cmd'])->toContain('docker rm')
        ->and($indexOf($all, 'Remove exited worker containers'))->toBeLessThan($indexOf($all, 'Remove unused Docker images older than a day'));
});

it('shows no diff of the environment file, which holds secrets', function () {
    $task = collect(Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/tasks/main.yml'))->firstWhere('name', 'Template env file');

    expect($task['diff'])->toBeFalse();
});

it('marks that Yak is updating only while the web container is replaced, also when that fails', function () {
    $replace = collect(Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/tasks/main.yml'))->firstWhere('name', 'Replace the Yak container');
    $marker = $replace['block'][0]['ansible.builtin.copy']['dest'];
    $caddyfile = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/ssl/templates/Caddyfile.j2');

    expect(array_column($replace['block'], 'name'))->toBe(['Mark that Yak is updating', 'Run Yak container', 'Wait for Yak container health', 'Wait until Yak answers requests'])
        ->and($replace['always'][0]['ansible.builtin.file'])->toBe(['path' => $marker, 'state' => 'absent'])
        ->and($caddyfile)->toContain('root ' . dirname($marker), 'try_files /' . basename($marker));
});
