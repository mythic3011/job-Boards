<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class ServiceHealContractTest extends TestCase
{
    public function test_long_running_services_are_labeled_and_one_shot_jobs_are_not(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['compose.yaml', 'compose.app.yml', 'compose.obs.yml'] as $file) {
            $contents = file_get_contents($root.'/'.$file);
            $this->assertIsString($contents);
            $this->assertStringContainsString('container_name: jobs-boards-service-heal', $contents);
            $this->assertStringContainsString('image: docker:27.5.1-cli', $contents);
            $this->assertStringContainsString('network_mode: none', $contents);
            $this->assertStringContainsString('/var/run/docker.sock:/var/run/docker.sock', $contents);
            $this->assertStringContainsString('./ops/heal/service-heal.sh:/usr/local/bin/service-heal.sh:ro', $contents);
            $this->assertStringNotContainsString('image: docker:latest', $contents);
            $heal = $this->serviceBlock($contents, 'service-heal');
            $this->assertStringNotContainsString('dev.jobs-boards.heal=true', $heal);
        }

        $compose = file_get_contents($root.'/compose.yaml');
        foreach (['nginx', 'auth-service', 'crowdsec', 'laravel.test', 'queue-worker', 'postgres', 'redis'] as $service) {
            $this->assertStringContainsString(
                'dev.jobs-boards.heal=true',
                $this->serviceBlock($compose, $service),
                $service.' must be eligible for auto-heal'
            );
        }
        foreach (['app-bootstrap-init', 'obs-bootstrap-init', 'auth-service-logs-init', 'crowdsec-key-init'] as $service) {
            $this->assertStringNotContainsString(
                'dev.jobs-boards.heal=true',
                $this->serviceBlock($compose, $service),
                $service.' must stay down after it finishes'
            );
        }

        $obs = file_get_contents($root.'/compose.obs.yml');
        $this->assertStringNotContainsString('dev.jobs-boards.heal=true', $this->serviceBlock($obs, 'grafana-data-init'));
        $this->assertStringNotContainsString('dev.jobs-boards.heal=true', $this->serviceBlock($obs, 'obs-bootstrap-init'));
    }

    public function test_healer_starts_an_exited_service_and_restarts_an_unhealthy_one(): void
    {
        $this->runHealer([
            'exited' => "redisdead01\n",
            'dead' => '',
            'unhealthy' => "nginxbad01\n",
            'names' => [
                'redisdead01' => '/jobs-boards-redis',
                'nginxbad01' => '/jobs-boards-nginx',
            ],
        ]);

        $log = $this->dockerLog;
        $this->assertStringContainsString("start redisdead01\n", $log);
        $this->assertStringContainsString("restart nginxbad01\n", $log);
        $this->assertDoesNotMatchRegularExpression('/^start nginxbad01$/m', $log);
    }

    public function test_healer_does_not_flap_inside_the_cooldown(): void
    {
        $state = $this->runHealer([
            'exited' => "redisdead01\n",
            'dead' => '',
            'unhealthy' => '',
            'names' => ['redisdead01' => '/jobs-boards-redis'],
        ]);
        $first = substr_count($this->dockerLog, "start redisdead01\n");
        $this->assertSame(1, $first);

        $this->runHealer([
            'exited' => "redisdead01\n",
            'dead' => '',
            'unhealthy' => '',
            'names' => ['redisdead01' => '/jobs-boards-redis'],
        ], $state);
        $this->assertStringNotContainsString('start redisdead01', $this->dockerLog);
    }

    public function test_healer_ignores_containers_without_the_label_and_its_own_container(): void
    {
        $this->runHealer([
            'exited' => "jobs-boards-service-heal\n",
            'dead' => '',
            'unhealthy' => '',
            'names' => ['jobs-boards-service-heal' => '/jobs-boards-service-heal'],
        ]);
        $this->assertStringNotContainsString('start jobs-boards-service-heal', $this->dockerLog);
        $this->assertStringNotContainsString('restart ', $this->dockerLog);
    }

    private string $dockerLog = '';

    /**
     * @param array{exited: string, dead: string, unhealthy: string, names: array<string, string>} $fixtures
     */
    private function runHealer(array $fixtures, ?string $stateDir = null): string
    {
        $root = dirname(__DIR__, 2);
        $work = sys_get_temp_dir().'/jobs-boards-heal-'.bin2hex(random_bytes(4));
        mkdir($work);
        $stateDir ??= $work.'/state';
        if (!is_dir($stateDir)) {
            mkdir($stateDir, 0700, true);
        }
        $bin = $work.'/bin';
        mkdir($bin);
        $fixtureDir = $work.'/fixtures';
        mkdir($fixtureDir);
        file_put_contents($fixtureDir.'/exited', $fixtures['exited']);
        file_put_contents($fixtureDir.'/dead', $fixtures['dead']);
        file_put_contents($fixtureDir.'/unhealthy', $fixtures['unhealthy']);
        $log = $work.'/docker.log';
        $nameLines = '';
        foreach ($fixtures['names'] as $id => $name) {
            $nameLines .= $id.' '.$name."\n";
        }
        file_put_contents($fixtureDir.'/names', $nameLines);
        file_put_contents($bin.'/docker', <<<'SH'
#!/bin/sh
set -eu
printf '%s\n' "$*" >> "$DOCKER_LOG"
if [ "$1" = "ps" ]; then
    case "$*" in
        *status=exited*) cat "$FIXTURE_DIR/exited" ;;
        *status=dead*) cat "$FIXTURE_DIR/dead" ;;
        *health=unhealthy*) cat "$FIXTURE_DIR/unhealthy" ;;
        *) exit 1 ;;
    esac
    exit 0
fi
if [ "$1" = "inspect" ]; then
    id=$(printf '%s\n' "$@" | tail -n 1)
    awk -v id="$id" '$1 == id { print substr($0, index($0, " ") + 1) }' "$FIXTURE_DIR/names"
    exit 0
fi
if [ "$1" = "start" ] || [ "$1" = "restart" ]; then
    exit 0
fi
exit 1
SH);
        chmod($bin.'/docker', 0755);
        $command = 'HEAL_ONCE=1 HEAL_COOLDOWN_SECONDS=30 HEAL_STATE_DIR='.escapeshellarg($stateDir)
            .' DOCKER_LOG='.escapeshellarg($log)
            .' FIXTURE_DIR='.escapeshellarg($fixtureDir)
            .' PATH='.escapeshellarg($bin).':$PATH /bin/sh '.escapeshellarg($root.'/ops/heal/service-heal.sh');
        exec($command, $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->dockerLog = (string) file_get_contents($log);

        return $stateDir;
    }

    private function serviceBlock(string $contents, string $service): string
    {
        $lines = preg_split("/\n/", $contents);
        $this->assertIsArray($lines);
        $servicesAt = null;
        foreach ($lines as $index => $line) {
            if (trim($line) === 'services:') {
                $servicesAt = $index;
                break;
            }
        }
        $this->assertNotNull($servicesAt);
        $indent = null;
        $count = count($lines);
        for ($index = $servicesAt + 1; $index < $count; $index++) {
            if (preg_match('/^( +)[A-Za-z0-9_.-]+:$/', $lines[$index], $matches) === 1) {
                $indent = strlen($matches[1]);
                break;
            }
        }
        $this->assertNotNull($indent);
        $start = null;
        for ($index = $servicesAt + 1; $index < $count; $index++) {
            if (preg_match('/^( *)'.preg_quote($service, '/').':$/', $lines[$index], $matches) === 1
                && strlen($matches[1]) === $indent) {
                $start = $index;
                break;
            }
        }
        $this->assertNotNull($start, "Missing service {$service}");
        $block = [$lines[$start]];
        for ($index = $start + 1; $index < $count; $index++) {
            if (preg_match('/^( *)[A-Za-z0-9_.-]+:$/', $lines[$index], $matches) === 1
                && strlen($matches[1]) <= $indent) {
                break;
            }
            $block[] = $line = $lines[$index];
        }

        return implode("\n", $block);
    }
}
