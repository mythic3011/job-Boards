<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class BlueTeamTrapPipelineContractTest extends TestCase
{
    public function test_decoy_and_fingerprint_logs_use_a_dedicated_trap_pipeline(): void
    {
        $root = dirname(__DIR__, 2);
        $acquis = file_get_contents($root.'/docker/crowdsec/acquis.d/fp-trap.yaml');
        $parser = file_get_contents($root.'/docker/crowdsec/parsers/s01-parse/blue-team-traps.yaml');
        $decoy = file_get_contents($root.'/docker/crowdsec/scenarios/web-decoy-probe.yaml');
        $nginx = file_get_contents($root.'/docker/nginx/nginx.conf');
        $compose = file_get_contents($root.'/compose.yaml');
        $composeApp = file_get_contents($root.'/compose.app.yml');

        $this->assertIsString($acquis);
        $this->assertStringContainsString('type: blue-team-trap', $acquis);
        $this->assertStringNotContainsString('type: nginx', $acquis);

        $this->assertIsString($parser);
        $this->assertStringContainsString("evt.Line.Labels.type == 'blue-team-trap'", $parser);
        $this->assertStringContainsString('evt.Parsed.source_ip', $parser);

        $this->assertIsString($decoy);
        $this->assertStringContainsString("evt.Line.Raw contains 'trap=web_decoy'", $decoy);
        $this->assertStringContainsString('trap_name=', $decoy);
        $this->assertStringNotContainsString("http_status == '404'", $decoy);

        $this->assertIsString($nginx);
        $location = $this->locationBlock($nginx, '/api/bot/fp-log');
        $this->assertStringContainsString('fastcgi_pass $php_upstream;', $location);
        $this->assertStringContainsString('access_log /var/log/nginx/fp-trap.log blue_team_fp_probe;', $location);
        $this->assertStringNotContainsString('try_files', $location);

        foreach ([$compose, $composeApp] as $file) {
            $this->assertIsString($file);
            $this->assertStringContainsString('docker/crowdsec/scenarios/banned-page-probe.yaml:/etc/crowdsec/scenarios/banned-page-probe.yaml:ro', $file);
            $this->assertStringContainsString('docker/crowdsec/scenarios/web-decoy-probe.yaml:/etc/crowdsec/scenarios/web-decoy-probe.yaml:ro', $file);
            $this->assertStringContainsString('docker/crowdsec/parsers/s01-parse/blue-team-traps.yaml:/etc/crowdsec/parsers/s01-parse/blue-team-traps.yaml:ro', $file);
        }
    }

    private function locationBlock(string $nginx, string $path): string
    {
        $needle = 'location = '.$path.' {';
        $start = strpos($nginx, $needle);
        $this->assertNotFalse($start);
        $end = strpos($nginx, "\n        location ", $start + strlen($needle));
        $this->assertNotFalse($end);

        return substr($nginx, $start, $end - $start);
    }
}
