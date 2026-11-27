<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\ObsConfigContract;
use Tests\Support\ObsTestFixtures;

/**
 * Verification path: sqlite-safe.
 */
class BlueTeamVmShellContractsTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repoRoot = dirname(__DIR__, 2);
    }

    public function test_obs_apply_fails_before_compose_when_monitoring_hash_is_not_runtime_usable(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $this->makeFakeDockerBin($tempDir, $dockerLog);
        $grafanaPasswordFile = $tempDir.'/grafana-admin-secret';
        file_put_contents($grafanaPasswordFile, $this->fixtureGrafanaAdminSecretContents());
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'apply'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'BT_GRAFANA_ADMIN_SECRET_FILE' => $grafanaPasswordFile,
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'MONITORING_PASSWORD_HASH' => 'not-a-valid-bcrypt',
                'SESSION_SECRET' => str_repeat('a', 64),
                'GRAFANA_ADMIN_SECRET_FILE' => $grafanaPasswordFile,
                'PROMETHEUS_PASSWORD_HASH' => password_hash($this->fixturePlainCredential('prometheus'), PASSWORD_BCRYPT),
            ],
        );

        $combinedOutput = $process->getOutput().$process->getErrorOutput();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('"check_id":"obs.bootstrap.required_env"', $combinedOutput);
        $this->assertStringContainsString('"status":"FAIL"', $combinedOutput);
        $this->assertStringNotContainsString(' up -d', @file_get_contents($dockerLog) ?: '');
    }

    public function test_obs_prepare_materializes_runtime_artifacts_without_running_compose(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $this->makeFakeDockerBin($tempDir, $dockerLog);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'prepare'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $generatedEnv = @file_get_contents($tempDir.'/state/runtime/obs.generated.env') ?: '';
        $renderedConfig = ObsConfigContract::derivedPath($tempDir.'/state', 'PROMETHEUS_WEB_CONFIG_FILE');
        $renderedGrafanaDatasources = ObsConfigContract::derivedPath($tempDir.'/state', 'GRAFANA_DATASOURCES_FILE');
        $grafanaPasswordFile = ObsConfigContract::derivedPath($tempDir.'/state', 'GRAFANA_ADMIN_SECRET_FILE');

        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('"check_id":"obs.bootstrap.required_env"', $combinedOutput);
        $this->assertStringContainsString('"status":"PASS"', $combinedOutput);
        $this->assertStringContainsString('PROMETHEUS_WEB_CONFIG_FILE='.$renderedConfig, $generatedEnv);
        $this->assertStringContainsString('GRAFANA_DATASOURCES_FILE='.$renderedGrafanaDatasources, $generatedEnv);
        $this->assertMatchesRegularExpression('/^GRAFANA_ADMIN_SECRET_FILE=.*grafana-admin-secret$/m', $generatedEnv);
        $this->assertStringContainsString("MONITORING_ADMIN_USERNAME=admin\n", $generatedEnv);
        $this->assertStringContainsString("DB_DATABASE=jobs_boards\n", $generatedEnv);
        $this->assertStringContainsString("DB_USERNAME=jobs_boards\n", $generatedEnv);
        $this->assertStringContainsString("GRAFANA_POSTGRES_SECRET=postgres-secret\n", $generatedEnv);
        $this->assertStringContainsString('CANONICAL_AUDIT_AUTH_SERVICE_SECRET='.str_repeat('c', 64), $generatedEnv);
        $this->assertFileExists($renderedConfig);
        $this->assertFileExists($renderedGrafanaDatasources);
        $this->assertFileExists($grafanaPasswordFile);
        $this->assertStringNotContainsString(' up -d', @file_get_contents($dockerLog) ?: '');
    }

    public function test_obs_prepare_derives_prometheus_hash_and_grafana_secret_from_monitoring_password_by_default(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $this->makeFakeDockerBin($tempDir, $dockerLog);
        $scriptPath = ObsTestFixtures::installBootstrapObsFixture($this->repoRoot, $tempDir);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $process = new Process(
            [$scriptPath, 'prepare'],
            $tempDir,
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
            ],
            null,
            20,
        );
        $process->run();

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $generatedEnv = @file_get_contents($tempDir.'/state/runtime/obs.generated.env') ?: '';
        $grafanaPasswordFile = ObsConfigContract::derivedPath($tempDir.'/state', 'GRAFANA_ADMIN_SECRET_FILE');
        $prometheusHashAudit = $this->findGeneratedSecretAuditRecord($tempDir.'/state/runtime/obs.generated-secrets.jsonl', 'PROMETHEUS_PASSWORD_HASH');
        $grafanaSecretAudit = $this->findGeneratedSecretAuditRecord($tempDir.'/state/runtime/obs.generated-secrets.jsonl', 'GRAFANA_ADMIN_SECRET_FILE');

        $this->assertSame(0, $process->getExitCode(), $combinedOutput);
        $this->assertMatchesRegularExpression('/^MONITORING_PASSWORD_HASH=.+$/m', $generatedEnv);
        $this->assertMatchesRegularExpression('/^PROMETHEUS_PASSWORD_HASH=.+$/m', $generatedEnv);
        $this->assertMatchesRegularExpression('/^GRAFANA_ADMIN_SECRET_FILE=.*grafana-admin-secret$/m', $generatedEnv);
        $this->assertFileExists($grafanaPasswordFile);
        $this->assertSame($this->fixturePlainCredential('monitoring'), file_get_contents($grafanaPasswordFile));
        $this->assertSame('MONITORING_PASSWORD', $prometheusHashAudit['source_field'] ?? null);
        $this->assertSame('derived_bcrypt', $prometheusHashAudit['mode'] ?? null);
        $this->assertSame('MONITORING_PASSWORD', $grafanaSecretAudit['source_field'] ?? null);
        $this->assertSame('materialized_secret_file', $grafanaSecretAudit['mode'] ?? null);
        $this->assertStringNotContainsString(' up -d', @file_get_contents($dockerLog) ?: '');
    }

    public function test_obs_prepare_enforces_single_monitoring_password_when_legacy_aliases_differ(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $this->makeFakeDockerBin($tempDir, $dockerLog);
        $scriptPath = ObsTestFixtures::installBootstrapObsFixture($this->repoRoot, $tempDir);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $process = new Process(
            [$scriptPath, 'prepare'],
            $tempDir,
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
            null,
            20,
        );
        $process->run();

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $grafanaPasswordFile = ObsConfigContract::derivedPath($tempDir.'/state', 'GRAFANA_ADMIN_SECRET_FILE');
        $generatedEnv = @file_get_contents($tempDir.'/state/runtime/obs.generated.env') ?: '';
        $prometheusHashAudit = $this->findGeneratedSecretAuditRecord($tempDir.'/state/runtime/obs.generated-secrets.jsonl', 'PROMETHEUS_PASSWORD_HASH');
        $grafanaSecretAudit = $this->findGeneratedSecretAuditRecord($tempDir.'/state/runtime/obs.generated-secrets.jsonl', 'GRAFANA_ADMIN_SECRET_FILE');

        $this->assertSame(0, $process->getExitCode(), $combinedOutput);
        $this->assertFileExists($grafanaPasswordFile);
        $this->assertSame($this->fixturePlainCredential('monitoring'), file_get_contents($grafanaPasswordFile));
        $this->assertStringContainsString('GRAFANA_PASSWORD='.$this->fixturePlainCredential('monitoring'), $generatedEnv);
        $this->assertStringContainsString('PROMETHEUS_PASSWORD='.$this->fixturePlainCredential('monitoring'), $generatedEnv);
        $this->assertSame('MONITORING_PASSWORD', $prometheusHashAudit['source_field'] ?? null);
        $this->assertSame('MONITORING_PASSWORD', $grafanaSecretAudit['source_field'] ?? null);
        $this->assertStringNotContainsString(' up -d', @file_get_contents($dockerLog) ?: '');
    }

    public function test_obs_prepare_normalizes_grafana_secret_permissions_even_when_existing_contents_already_match(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $this->makeFakeDockerBin($tempDir, $dockerLog);
        $scriptPath = ObsTestFixtures::installBootstrapObsFixture($this->repoRoot, $tempDir);
        $grafanaPasswordFile = ObsConfigContract::derivedPath($tempDir.'/state', 'GRAFANA_ADMIN_SECRET_FILE');

        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");
        mkdir(dirname($grafanaPasswordFile), 0777, true);
        file_put_contents($grafanaPasswordFile, $this->fixturePlainCredential('grafana'));
        chmod($grafanaPasswordFile, 0600);

        $process = new Process(
            [$scriptPath, 'prepare'],
            $tempDir,
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
            null,
            20,
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertSame(0640, fileperms($grafanaPasswordFile) & 0777);
    }

    public function test_obs_prepare_refreshes_persisted_runtime_inputs_when_operator_env_changes(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $this->makeFakeDockerBin($tempDir, $dockerLog);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $firstRun = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'prepare'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'first-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );
        $secondRun = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'prepare'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'second-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );

        $generatedEnv = @file_get_contents($tempDir.'/state/runtime/obs.generated.env') ?: '';

        $this->assertSame(0, $firstRun->getExitCode());
        $this->assertSame(0, $secondRun->getExitCode());
        $this->assertStringContainsString("GRAFANA_POSTGRES_SECRET=second-secret\n", $generatedEnv);
        $this->assertStringNotContainsString("GRAFANA_POSTGRES_SECRET=first-secret\n", $generatedEnv);
    }

    public function test_obs_apply_fails_before_compose_when_prometheus_runtime_config_cannot_be_rendered(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $this->makeFakeDockerBin($tempDir, $dockerLog);
        $grafanaPasswordFile = $tempDir.'/grafana-admin-secret';
        file_put_contents($grafanaPasswordFile, $this->fixtureGrafanaAdminSecretContents());
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");
        file_put_contents($tempDir.'/rendered-blocker', 'not-a-directory');

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'apply'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/rendered-blocker',
                'BT_GRAFANA_ADMIN_SECRET_FILE' => $grafanaPasswordFile,
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'MONITORING_PASSWORD_HASH' => password_hash($this->fixturePlainCredential('monitoring'), PASSWORD_BCRYPT),
                'SESSION_SECRET' => str_repeat('b', 64),
                'GRAFANA_ADMIN_SECRET_FILE' => $grafanaPasswordFile,
                'PROMETHEUS_PASSWORD_HASH' => password_hash($this->fixturePlainCredential('prometheus'), PASSWORD_BCRYPT),
            ],
        );

        $combinedOutput = $process->getOutput().$process->getErrorOutput();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('"check_id":"obs.bootstrap.required_env"', $combinedOutput);
        $this->assertStringContainsString('"status":"FAIL"', $combinedOutput);
        $this->assertStringNotContainsString(' up -d', @file_get_contents($dockerLog) ?: '');
    }

    public function test_obs_compose_defaults_prometheus_runtime_web_config_path_to_the_bootstrap_render_location(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.obs.yml');

        $this->assertIsString($contents);
        $this->assertStringContainsString(ObsConfigContract::fallbackExpression('PROMETHEUS_WEB_CONFIG_FILE'), $contents);
        $this->assertStringNotContainsString('${PROMETHEUS_WEB_CONFIG_FILE:?Set PROMETHEUS_WEB_CONFIG_FILE before obs apply}', $contents);
    }

    public function test_obs_compose_defaults_grafana_runtime_artifact_paths_to_bootstrap_outputs(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.obs.yml');

        $this->assertIsString($contents);
        $this->assertStringContainsString(ObsConfigContract::fallbackExpression('GRAFANA_DATASOURCES_FILE').':/etc/grafana/provisioning/datasources/datasources.yaml:ro', $contents);
        $this->assertStringContainsString(ObsConfigContract::fallbackExpression('GRAFANA_ADMIN_SECRET_FILE').':/run/secrets/grafana_admin_secret:ro', $contents);
        $this->assertStringNotContainsString('./docker/grafana/provisioning/datasources/datasources.yaml:/etc/grafana/provisioning/datasources/datasources.yaml:ro', $contents);
    }

    public function test_obs_compose_auth_service_healthcheck_uses_a_single_explicit_port_authority(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.obs.yml');

        $this->assertIsString($contents);
        $this->assertStringContainsString('PORT: "3000"', $contents);
        $this->assertStringContainsString('"http://127.0.0.1:3000/health"', $contents);
        $this->assertStringNotContainsString('${PORT:-3000}', $contents);
    }

    public function test_obs_compose_grafana_joins_app_plane_with_explicit_postgres_datasource_env(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.obs.yml');

        $this->assertIsString($contents);
        $this->assertStringContainsString('GRAFANA_POSTGRES_URL: ${GRAFANA_POSTGRES_URL:-postgres:5432}', $contents);
        $this->assertStringContainsString('GRAFANA_POSTGRES_DATABASE: ${DB_DATABASE:?Set DB_DATABASE before obs apply}', $contents);
        $this->assertStringContainsString('GRAFANA_POSTGRES_USER: ${DB_USERNAME:?Set DB_USERNAME before obs apply}', $contents);
        $this->assertStringContainsString('GRAFANA_POSTGRES_SECRET: ${GRAFANA_POSTGRES_SECRET:?Set GRAFANA_POSTGRES_SECRET before obs apply}', $contents);
        $this->assertStringContainsString('GRAFANA_POSTGRES_SSLMODE: ${GRAFANA_POSTGRES_SSLMODE:-prefer}', $contents);
        $this->assertStringNotContainsString('GRAFANA_POSTGRES_PASSWORD:', $contents);
        $this->assertStringNotContainsString('DB_PASSWORD', $contents);
        $this->assertMatchesRegularExpression(
            "/^  grafana:\\n(?:(?:    |      ).*\\n)*?    networks:\\n      - obs-plane\\n      - app-plane\\n/m",
            $contents
        );
    }

    public function test_obs_compose_grafana_exports_prometheus_datasource_credentials(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.obs.yml');

        $this->assertIsString($contents);
        $this->assertMatchesRegularExpression(
            '/^  grafana:\n(?:(?:    |      ).*\n)*?      GRAFANA_PROMETHEUS_USER: \$\{MONITORING_ADMIN_USERNAME:-admin\}\n      GRAFANA_PROMETHEUS_SECRET: \$\{PROMETHEUS_PASSWORD:\?Set PROMETHEUS_PASSWORD before obs apply\}/m',
            $contents
        );
    }

    public function test_app_and_obs_compose_allow_an_explicit_app_plane_network_override(): void
    {
        $appContents = file_get_contents($this->repoRoot.'/compose.app.yml');
        $obsContents = file_get_contents($this->repoRoot.'/compose.obs.yml');

        $this->assertIsString($appContents);
        $this->assertIsString($obsContents);
        $this->assertStringContainsString("  app-plane:\n    name:", $appContents);
        $this->assertStringContainsString("  app-plane:\n    name:", $obsContents);
        $this->assertStringContainsString('driver: bridge', $appContents);
        $this->assertStringContainsString('driver: bridge', $obsContents);
        $this->assertStringContainsString('ipam:', $appContents);
        $this->assertStringContainsString('ipam:', $obsContents);
        $this->assertStringContainsString('subnet: 172.29.0.0/24', $appContents);
        $this->assertStringContainsString('subnet: 172.29.0.0/24', $obsContents);
        $this->assertStringContainsString('name: "${BT_APP_PLANE_NETWORK_NAME:-${COMPOSE_PROJECT_NAME:-jobs-borads}_app-plane}"', $appContents);
        $this->assertStringContainsString('name: "${BT_APP_PLANE_NETWORK_NAME:-${COMPOSE_PROJECT_NAME:-jobs-borads}_app-plane}"', $obsContents);
    }

    public function test_split_plane_docs_keep_the_default_app_plane_subnet_as_a_fixed_contract(): void
    {
        $readmeContents = file_get_contents($this->repoRoot.'/README.md');
        $runbookContents = file_get_contents($this->repoRoot.'/docs/runbooks/operator-preconditions-blue-team-vm.md');
        $bootstrapContents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh');

        $this->assertIsString($readmeContents);
        $this->assertIsString($runbookContents);
        $this->assertIsString($bootstrapContents);
        $this->assertStringContainsString('172.29.0.0/24', $readmeContents);
        $this->assertStringContainsString('172.29.0.0/24', $runbookContents);
        $this->assertStringNotContainsString('BT_APP_PLANE_SUBNET=<compatible_subnet>', $readmeContents);
        $this->assertStringNotContainsString('must also export `BT_APP_PLANE_SUBNET` explicitly', $runbookContents);
        $this->assertStringNotContainsString('BT_APP_PLANE_SUBNET explicitly', $bootstrapContents);
    }

    public function test_obs_compose_initializes_grafana_volume_permissions_before_starting_grafana(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.obs.yml');

        $this->assertIsString($contents);
        $this->assertStringContainsString("  grafana-data-init:\n", $contents);
        $this->assertStringContainsString('image: alpine:3.20', $contents);
        $this->assertStringContainsString('user: "0:0"', $contents);
        $this->assertStringContainsString('mkdir -p /var/lib/grafana/plugins && chown -R 472:0 /var/lib/grafana', $contents);
        $this->assertStringContainsString("network_mode: none\n", $contents);
        $this->assertStringContainsString("restart: \"no\"\n", $contents);
        $this->assertStringContainsString("      grafana-data-init:\n        condition: service_completed_successfully", $contents);
    }

    public function test_obs_compose_initializes_auth_service_log_volume_permissions_before_starting_auth_service(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.obs.yml');

        $this->assertIsString($contents);
        $this->assertStringContainsString("  auth-service-logs-init:\n", $contents);
        $this->assertStringContainsString('image: "${BT_OBS_AUTH_SERVICE_IMAGE:-${COMPOSE_PROJECT_NAME:-jobs-borads}-auth-service}"', $contents);
        $this->assertMatchesRegularExpression(
            '/^  auth-service:\\n(?:(?:    |      ).*\\n)*?    image: "\\$\\{BT_OBS_AUTH_SERVICE_IMAGE:-\\$\\{COMPOSE_PROJECT_NAME:-jobs-borads\\}-auth-service\\}"\\n/m',
            $contents
        );
        $this->assertStringContainsString('user: "0:0"', $contents);
        $this->assertStringContainsString('mkdir -p /var/log/auth-service && chown -R 100:101 /var/log/auth-service', $contents);
        $this->assertStringContainsString("      auth-service-logs-init:\n        condition: service_completed_successfully", $contents);
        $this->assertStringContainsString("      obs-bootstrap-init:\n        condition: service_completed_successfully", $contents);
        $this->assertStringContainsString('COMPAT_ENV_FILE="/var/lib/blue-team-vm/runtime/compat.shell.env"', $contents);
        $this->assertStringContainsString('GENERATED_ENV_FILE="/var/lib/blue-team-vm/runtime/obs.generated.env"', $contents);
        $this->assertStringContainsString('if [ -r "$${COMPAT_ENV_FILE}" ]; then', $contents);
        $this->assertStringContainsString('. "$${COMPAT_ENV_FILE}"', $contents);
        $this->assertStringContainsString('if [ -r "$${GENERATED_ENV_FILE}" ]; then', $contents);
        $this->assertStringContainsString('. "$${GENERATED_ENV_FILE}"', $contents);
        $this->assertStringContainsString('exec node index.js', $contents);
    }

    public function test_combined_compose_initializes_auth_service_log_volume_permissions_before_starting_auth_service(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.yaml');

        $this->assertIsString($contents);
        $this->assertStringContainsString("  auth-service-logs-init:\n", $contents);
        $this->assertStringContainsString('image: "${COMPOSE_PROJECT_NAME:-jobs-borads}-auth-service"', $contents);
        $this->assertStringContainsString('user: "0:0"', $contents);
        $this->assertStringContainsString('mkdir -p /var/log/auth-service && chown -R 100:101 /var/log/auth-service', $contents);
        $this->assertMatchesRegularExpression(
            '/^\s{4}auth-service:\n(?:(?:\s{6,}.*\n))*?\s{8}depends_on:\n(?:(?:\s{10,}.*\n))*?\s{12}auth-service-logs-init:\n\s{16}condition: service_completed_successfully/m',
            $contents
        );
    }

    public function test_app_compose_uses_an_explicit_front_proxy_allowlist_for_https_aware_urls(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.app.yml');
        $commonContents = file_get_contents($this->repoRoot.'/ops/lib/common.sh');

        $this->assertIsString($contents);
        $this->assertIsString($commonContents);
        $this->assertStringContainsString('TRUSTED_PROXIES: ${TRUSTED_PROXIES:-172.29.0.20}', $contents);
        $this->assertStringContainsString('TRUSTED_PROXY_HEADERS: ${TRUSTED_PROXY_HEADERS:-x_forwarded}', $contents);
        $this->assertStringContainsString('ipv4_address: 172.29.0.20', $contents);
        $this->assertStringContainsString("printf '%s\\n' \"172.29.0.0/24\"", $commonContents);
    }

    public function test_app_compose_requires_an_explicit_honeypot_source_artifact_path(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.app.yml');

        $this->assertIsString($contents);
        $this->assertStringContainsString('${BT_HONEYPOT_SOURCE:-./docker/nginx/includes/blue-team-honeypot.conf}:/etc/nginx/includes/blue-team-honeypot.conf:ro', $contents);
        $this->assertStringNotContainsString('/opt/blue-team/nginx/includes/blue-team-honeypot.conf:/etc/nginx/includes/blue-team-honeypot.conf:ro', $contents);
    }

    public function test_app_compose_passes_monitoring_access_policy_env_to_nginx(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.app.yml');

        $this->assertIsString($contents);
        $this->assertStringContainsString('MONITORING_ACCESS_MODE: "${MONITORING_ACCESS_MODE:-internal-only}"', $contents);
        $this->assertStringContainsString('MONITORING_ALLOWED_CIDRS: "${MONITORING_ALLOWED_CIDRS:-127.0.0.1/32,172.29.0.0/24}"', $contents);
        $this->assertStringNotContainsString('MONITORING_PASSWORD: "${MONITORING_PASSWORD}"', $contents);
    }

    public function test_nginx_entrypoint_does_not_generate_dead_monitoring_htpasswd_artifacts(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/nginx/entrypoint.sh');

        $this->assertIsString($contents);
        $this->assertStringNotContainsString('monitoring.htpasswd', $contents);
        $this->assertStringNotContainsString('Generating monitoring htpasswd', $contents);
    }

    public function test_app_compose_keeps_crowdsec_image_bootstrap_and_healthchecks_appsec_readiness(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.app.yml');
        $appsecConfig = file_get_contents($this->repoRoot.'/docker/crowdsec/appsec-configs/appsec-default.yaml');

        $this->assertIsString($contents);
        $this->assertIsString($appsecConfig);
        $this->assertStringNotContainsString('entrypoint: ["/entrypoint.sh"]', $contents);
        $this->assertStringNotContainsString('./docker/crowdsec/entrypoint.sh:/entrypoint.sh:ro', $contents);
        $this->assertStringContainsString('./docker/crowdsec/appsec-configs/appsec-default.yaml:/etc/crowdsec/appsec-configs/appsec-default.yaml:ro', $contents);
        $this->assertStringContainsString('COLLECTIONS: "${CROWDSEC_REQUIRED_APPSEC_COLLECTIONS:-crowdsecurity/appsec-virtual-patching}"', $contents);
        $this->assertStringContainsString('APPSEC_CONFIGS: "${CROWDSEC_REQUIRED_APPSEC_CONFIG:-crowdsecurity/appsec-default}"', $contents);
        $this->assertStringContainsString('ENROLL_KEY: "${CROWDSEC_ENROLL_KEY:-}"', $contents);
        $this->assertStringContainsString('DISABLE_ONLINE_API: "${CROWDSEC_DISABLE_ONLINE_API:-true}"', $contents);
        $this->assertStringContainsString('cscli appsec-configs list -c /etc/crowdsec/config.yaml', $contents);
        $this->assertStringContainsString('grep -Fq "${CROWDSEC_REQUIRED_APPSEC_CONFIG:-crowdsecurity/appsec-default}"', $contents);
        $this->assertStringContainsString("cscli appsec-rules list -c /etc/crowdsec/config.yaml", $contents);
        $this->assertStringContainsString("grep -Fq ''crowdsecurity/vpatch-''", $contents);
        $this->assertStringContainsString('name: crowdsecurity/appsec-default', $appsecConfig);
        $this->assertStringNotContainsString('crowdsecurity/appsec-generic-test', $appsecConfig);
        $this->assertStringNotContainsString('crowdsecurity/experimental-*', $appsecConfig);
        $this->assertStringNotContainsString('crowdsecurity/generic-*', $appsecConfig);
    }

    public function test_app_compose_waits_for_crowdsec_key_initialization_before_starting_nginx(): void
    {
        $contents = file_get_contents($this->repoRoot.'/compose.app.yml');

        $this->assertIsString($contents);
        $this->assertMatchesRegularExpression(
            "/^  nginx:\\n(?:(?:    |      ).*\\n)*?    depends_on:\\n      laravel\\.test:\\n        condition: service_started\\n      crowdsec-key-init:\\n        condition: service_completed_successfully\\n/m",
            $contents
        );
    }

    public function test_blue_team_vm_common_defaults_keep_the_host_managed_honeypot_source_path(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/lib/common.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('bt_managed_honeypot_source()', $contents);
        $this->assertStringContainsString('printf \'%s\\n\' "/opt/blue-team/nginx/includes/blue-team-honeypot.conf"', $contents);
        $this->assertStringContainsString('bt_resolve_honeypot_source()', $contents);
        $this->assertStringNotContainsString(': "${BT_HONEYPOT_SOURCE:=/opt/blue-team/nginx/includes/blue-team-honeypot.conf}"', $contents);
    }

    public function test_blue_team_vm_common_preloads_repo_local_honeypot_source_for_compose_entrypoints(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/lib/common.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('bt_preload_compose_honeypot_source "${preserved_env_keys}"', $contents);
        $this->assertStringContainsString('bt_repo_honeypot_source()', $contents);
        $this->assertStringContainsString('bt_managed_honeypot_source()', $contents);
        $this->assertStringContainsString('printf \'%s\\n\' "${BT_ROOT_DIR}/docker/nginx/includes/blue-team-honeypot.conf"', $contents);
        $this->assertStringContainsString('resolved_honeypot_source="$(bt_resolve_honeypot_source compose)"', $contents);
    }

    public function test_honeypot_source_resolver_distinguishes_managed_host_and_compose_paths(): void
    {
        $tempRoot = $this->makeTempDir();
        mkdir($tempRoot.'/docker/nginx/includes', 0777, true);
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);
        file_put_contents($tempRoot.'/docker/nginx/includes/blue-team-honeypot.conf', "location = /.env { return 403; }\n");

        $helperPath = $tempRoot.'/resolve-honeypot-source.sh';
        $this->writeExecutable($helperPath, <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail
source "$(dirname "$0")/ops/lib/common.sh"
printf 'host=%s\n' "$(bt_resolve_honeypot_source host)"
printf 'compose=%s\n' "$(bt_resolve_honeypot_source compose)"
BASH);

        $process = new Process([$helperPath], $tempRoot, null, null, 20);
        $process->mustRun();
        $output = $process->getOutput();

        $this->assertStringContainsString("host=/opt/blue-team/nginx/includes/blue-team-honeypot.conf\n", $output);
        $this->assertStringContainsString("compose={$tempRoot}/docker/nginx/includes/blue-team-honeypot.conf\n", $output);
    }

    public function test_host_bootstrap_and_honeypot_scripts_use_the_shared_honeypot_source_resolver(): void
    {
        $bootstrapContents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-host.sh');
        $honeypotContents = file_get_contents($this->repoRoot.'/ops/host/04-honeypot-lite.sh');

        $this->assertIsString($bootstrapContents);
        $this->assertIsString($honeypotContents);
        $this->assertStringContainsString('bt_resolve_honeypot_source host', $bootstrapContents);
        $this->assertStringContainsString('bt_resolve_honeypot_source host', $honeypotContents);
        $this->assertStringNotContainsString('/opt/blue-team/nginx/includes/blue-team-honeypot.conf', $bootstrapContents);
        $this->assertStringNotContainsString('/opt/blue-team/nginx/includes/blue-team-honeypot.conf', $honeypotContents);
    }

    public function test_nginx_conf_maps_default_honeypot_probe_names_for_decoy_logs(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/nginx/nginx.conf');

        $this->assertIsString($contents);
        $this->assertStringContainsString('map $uri $blue_team_trap_name {', $contents);
        $this->assertStringContainsString('/.env env_probe;', $contents);
        $this->assertStringContainsString('/.git/config git_probe;', $contents);
        $this->assertStringContainsString('/phpmyadmin phpmyadmin_probe;', $contents);
        $this->assertStringContainsString('/wp-login.php wp_probe;', $contents);
        $this->assertStringContainsString('/admin-old admin_old_probe;', $contents);
    }

    public function test_nginx_crowdsec_recovery_can_render_bouncer_config_after_key_arrives(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/nginx/nginx.conf');

        $this->assertIsString($contents);
        $this->assertStringContainsString('local template_path = "/etc/nginx/crowdsec-bouncer.conf.template"', $contents);
        $this->assertStringContainsString('_G.bt_crowdsec_render_config = function()', $contents);
        $this->assertStringContainsString('${CROWDSEC_BOUNCER_API_KEY}', $contents);
        $this->assertStringContainsString('local rendered = string.gsub(template, "${CROWDSEC_BOUNCER_API_KEY}", function()', $contents);
        $this->assertStringContainsString('return key', $contents);
        $this->assertStringContainsString('rendered bouncer config from template', $contents);
        $this->assertStringNotContainsString('local retry_max_attempts = 12', $contents);
        $this->assertStringNotContainsString('if recovery_attempts >= retry_max_attempts then', $contents);
    }

    public function test_nginx_crowdsec_recovery_throttles_repeated_warning_logs(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/nginx/nginx.conf');

        $this->assertIsString($contents);
        $this->assertStringContainsString('local should_log_warning = recovery_attempts <= 3 or recovery_attempts % 12 == 0', $contents);
        $this->assertStringContainsString('if should_log_warning then', $contents);
    }

    public function test_nginx_crowdsec_worker_shutdown_errors_are_treated_as_non_fatal_during_restart(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/nginx/nginx.conf');

        $this->assertIsString($contents);
        $this->assertStringContainsString('local function is_worker_shutdown_error(err)', $contents);
        $this->assertStringContainsString('string.find(message, "worker is exiting", 1, true)', $contents);
        $this->assertStringContainsString('string.find(message, "process exiting", 1, true)', $contents);
        $this->assertStringContainsString('[Crowdsec] worker shutdown detected; skipping runtime setup', $contents);
        $this->assertStringContainsString('[Crowdsec] worker shutdown detected; skipping recovery timer setup', $contents);
    }

    public function test_obs_promtail_scrapes_auth_service_structured_logs(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/promtail/config.yaml');

        $this->assertIsString($contents);
        $this->assertStringContainsString('- job_name: auth-service', $contents);
        $this->assertStringContainsString('job: auth-service', $contents);
        $this->assertStringContainsString('app: auth-service', $contents);
        $this->assertStringContainsString('__path__: /var/log/auth-service/*.log', $contents);
    }

    public function test_obs_grafana_provisions_auth_service_audit_dashboard(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/grafana/provisioning/dashboards/auth-service-audit.json');

        $this->assertIsString($contents);
        $this->assertStringContainsString('"uid": "auth-service-audit"', $contents);
        $this->assertStringContainsString('audit.canonical_mirror.dropped', $contents);
        $this->assertStringContainsString('{app=\\"auth-service\\"}', $contents);
        $this->assertStringContainsString('audit\\\\.auth\\\\..*', $contents);
    }

    public function test_obs_grafana_dashboard_links_include_the_public_subpath(): void
    {
        $dashboardFiles = glob($this->repoRoot.'/docker/grafana/provisioning/dashboards/*.json');

        $this->assertIsArray($dashboardFiles);
        $this->assertNotEmpty($dashboardFiles);

        foreach ($dashboardFiles as $dashboardFile) {
            $contents = file_get_contents($dashboardFile);

            $this->assertIsString($contents);
            $this->assertStringNotContainsString('"url": "/d/', $contents, basename($dashboardFile).' must not bypass the Grafana subpath.');
        }

        $overview = file_get_contents($this->repoRoot.'/docker/grafana/provisioning/dashboards/overview-oncall.json');

        $this->assertIsString($overview);
        $this->assertStringContainsString('"title": "Auth Service Audit"', $overview);
        $this->assertStringContainsString('"url": "/monitoring/grafana/d/auth-service-audit/auth-service-audit"', $overview);
        $this->assertStringContainsString('"url": "/monitoring/grafana/d/http-edge/http-waf-edge"', $overview);
        $this->assertStringContainsString('"title": "Laravel App Logs"', $overview);
        $this->assertStringContainsString('"url": "/monitoring/grafana/d/laravel-logs/laravel-app-logs"', $overview);
        $this->assertStringContainsString('"url": "/monitoring/grafana/d/queue-workers/queue-workers"', $overview);
        $this->assertStringContainsString('"url": "/monitoring/grafana/d/infra-postgres/infra-postgres"', $overview);
    }

    public function test_obs_grafana_provisions_stable_prometheus_and_loki_datasource_uids(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/grafana/provisioning/datasources/datasources.yaml');

        $this->assertIsString($contents);
        $this->assertStringContainsString('name: Prometheus', $contents);
        $this->assertStringContainsString('uid: PBFA97CFB590B2093', $contents);
        $this->assertStringContainsString('type: prometheus', $contents);
        $this->assertStringContainsString('basicAuth: true', $contents);
        $this->assertStringContainsString('basicAuthUser: $GRAFANA_PROMETHEUS_USER', $contents);
        $this->assertStringContainsString('basicAuthPassword: $GRAFANA_PROMETHEUS_SECRET', $contents);
        $this->assertStringContainsString('name: Loki', $contents);
        $this->assertStringContainsString('uid: P8E80F9AEF21F6940', $contents);
        $this->assertStringContainsString('type: loki', $contents);
        $this->assertStringContainsString('url: http://loki:3100', $contents);
    }

    public function test_obs_grafana_provisions_stable_postgres_datasource_uid(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/grafana/provisioning/datasources/datasources.yaml');

        $this->assertIsString($contents);
        $this->assertStringContainsString('name: Postgres', $contents);
        $this->assertStringContainsString('uid: P8E949C5F1FC6F134', $contents);
        $this->assertStringContainsString('type: postgres', $contents);
        $this->assertStringContainsString('url: $GRAFANA_POSTGRES_URL', $contents);
        $this->assertStringContainsString('user: $GRAFANA_POSTGRES_USER', $contents);
        $this->assertStringContainsString('password: $GRAFANA_POSTGRES_SECRET', $contents);
        $this->assertStringNotContainsString('GRAFANA_POSTGRES_PASSWORD', $contents);
        $this->assertStringContainsString('database: $GRAFANA_POSTGRES_DATABASE', $contents);
        $this->assertStringContainsString('sslmode: $GRAFANA_POSTGRES_SSLMODE', $contents);
    }

    public function test_obs_grafana_datasource_template_keeps_stable_uids_without_hardcoded_stale_alias_cleanup(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/grafana/provisioning/datasources/datasources.yaml');

        $this->assertIsString($contents);
        $this->assertStringNotContainsString('deleteDatasources:', $contents);
        $this->assertStringNotContainsString('prune: true', $contents);
        $this->assertStringNotContainsString('JobsBoards-Postgres', $contents);
    }

    public function test_obs_prepare_renders_grafana_runtime_datasource_config_with_detected_uid_aliases(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $tempDir.'/fake-bin';
        mkdir($fakeBin, 0777, true);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "\$*" >> "{$dockerLog}"
if [[ "\${1:-}" == "compose" && "\${2:-}" == "-f" && "\${4:-}" == "config" ]]; then
  cat <<'JSON'
{"name":"jobs-borads","services":{"grafana":{"volumes":[{"type":"volume","source":"grafana-data","target":"/var/lib/grafana"}]}},"volumes":{"grafana-data":{"name":"jobs-borads_grafana-data"}}}
JSON
  exit 0
fi
if [[ "\${1:-}" == "volume" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_grafana-data" ]]; then
  exit 0
fi
if [[ "\${1:-}" == "run" ]]; then
  cat <<'JSON'
[{"orgId":1,"name":"JobsBoards-Postgres","uid":"P8E949C5F1FC6F134"}]
JSON
  exit 0
fi
exit 0
BASH);

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'prepare'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );

        $renderedGrafanaDatasources = @file_get_contents($tempDir.'/state/rendered/grafana.datasources.yml') ?: '';
        $generatedEnv = @file_get_contents($tempDir.'/state/runtime/obs.generated.env') ?: '';

        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('GRAFANA_DATASOURCES_FILE='.$tempDir.'/state/rendered/grafana.datasources.yml', $generatedEnv);
        $this->assertStringContainsString('deleteDatasources:', $renderedGrafanaDatasources);
        $this->assertStringContainsString('JobsBoards-Postgres', $renderedGrafanaDatasources);
        $this->assertStringContainsString('uid: P8E949C5F1FC6F134', $renderedGrafanaDatasources);
        $this->assertStringContainsString('basicAuthUser: $GRAFANA_PROMETHEUS_USER', $renderedGrafanaDatasources);
        $this->assertStringContainsString('basicAuthPassword: $GRAFANA_PROMETHEUS_SECRET', $renderedGrafanaDatasources);
    }

    public function test_obs_prepare_soft_fails_grafana_alias_detection_when_helper_container_cannot_inspect_volume(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $tempDir.'/fake-bin';
        mkdir($fakeBin, 0777, true);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "\$*" >> "{$dockerLog}"
if [[ "\${1:-}" == "compose" && "\${2:-}" == "-f" && "\${4:-}" == "config" ]]; then
  cat <<'JSON'
{"name":"jobs-borads","services":{"grafana":{"volumes":[{"type":"volume","source":"grafana-data","target":"/var/lib/grafana"}]}},"volumes":{"grafana-data":{"name":"jobs-borads_grafana-data"}}}
JSON
  exit 0
fi
if [[ "\${1:-}" == "volume" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_grafana-data" ]]; then
  exit 0
fi
if [[ "\${1:-}" == "run" ]]; then
  exit 42
fi
exit 0
BASH);

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'prepare'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $renderedGrafanaDatasources = @file_get_contents($tempDir.'/state/rendered/grafana.datasources.yml') ?: '';

        $this->assertSame(0, $process->getExitCode(), $combinedOutput);
        $this->assertStringContainsString('Unable to inspect existing Grafana datasource aliases from Docker volume jobs-borads_grafana-data.', $combinedOutput);
        $this->assertStringContainsString('deleteDatasources:', $renderedGrafanaDatasources);
        $this->assertStringNotContainsString('JobsBoards-Postgres', $renderedGrafanaDatasources);
    }

    public function test_obs_prepare_uses_a_host_accessible_grafana_volume_mountpoint_before_falling_back_to_a_helper_container(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $tempDir.'/fake-bin';
        $grafanaVolumeMountpoint = $tempDir.'/grafana-volume';
        mkdir($fakeBin, 0777, true);
        mkdir($grafanaVolumeMountpoint, 0777, true);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");
        $this->createGrafanaDatasourceDb(
            $grafanaVolumeMountpoint.'/grafana.db',
            [
                ['org_id' => 1, 'name' => 'JobsBoards-Postgres', 'uid' => 'P8E949C5F1FC6F134'],
            ],
        );

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "\$*" >> "{$dockerLog}"
if [[ "\${1:-}" == "compose" && "\${2:-}" == "-f" && "\${4:-}" == "config" ]]; then
  cat <<'JSON'
{"name":"jobs-borads","services":{"grafana":{"volumes":[{"type":"volume","source":"grafana-data","target":"/var/lib/grafana"}]}},"volumes":{"grafana-data":{"name":"jobs-borads_grafana-data"}}}
JSON
  exit 0
fi
if [[ "\${1:-}" == "volume" && "\${2:-}" == "inspect" && "\${3:-}" == "-f" && "\${5:-}" == "jobs-borads_grafana-data" ]]; then
  printf '%s\n' "{$grafanaVolumeMountpoint}"
  exit 0
fi
if [[ "\${1:-}" == "volume" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_grafana-data" ]]; then
  exit 0
fi
if [[ "\${1:-}" == "run" ]]; then
  exit 42
fi
exit 0
BASH);

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'prepare'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );

        $renderedGrafanaDatasources = @file_get_contents($tempDir.'/state/rendered/grafana.datasources.yml') ?: '';
        $dockerCommands = @file_get_contents($dockerLog) ?: '';

        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('JobsBoards-Postgres', $renderedGrafanaDatasources);
        $this->assertStringNotContainsString("run --rm\n", $dockerCommands);
    }

    public function test_obs_apply_uses_a_detected_existing_app_plane_network_when_default_name_is_missing(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $dockerEnvLog = $tempDir.'/docker-env.log';
        $fakeBin = $tempDir.'/fake-bin';
        mkdir($fakeBin, 0777, true);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "\$*" >> "{$dockerLog}"
if [[ "\${1:-}" == "compose" && "\${2:-}" == "-f" && "\${4:-}" == "config" ]]; then
  cat <<'JSON'
{"name":"jobs-borads","services":{"grafana":{"volumes":[{"type":"volume","source":"grafana-data","target":"/var/lib/grafana"}]}},"volumes":{"grafana-data":{"name":"jobs-borads_grafana-data"}}}
JSON
  exit 0
fi
if [[ "\${1:-}" == "volume" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_grafana-data" ]]; then
  exit 0
fi
if [[ "\${1:-}" == "run" ]]; then
  printf '[]'
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_app-plane" ]]; then
  exit 1
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "canonical-audit-visibility_app-plane" ]]; then
  cat <<'JSON'
[{"IPAM":{"Config":[{"Subnet":"172.29.0.0/24"}]}}]
JSON
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "-f" && "\${5:-}" == "canonical-audit-visibility_app-plane" ]]; then
  printf '172.29.0.0/24\n'
  exit 0
fi
if [[ "\${1:-}" == "inspect" && "\${2:-}" == "-f" && "\${4:-}" == "jobs-boards-nginx" ]]; then
  printf 'canonical-audit-visibility_app-plane\n'
  exit 0
fi
if [[ "\${1:-}" == "compose" && "\${4:-}" == "up" && "\${5:-}" == "-d" ]]; then
  printf 'BT_APP_PLANE_NETWORK_NAME=%s\n' "\${BT_APP_PLANE_NETWORK_NAME:-}" >> "{$dockerEnvLog}"
  exit 23
fi
exit 0
BASH);

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'apply'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $dockerEnvOutput = (string) @file_get_contents($dockerEnvLog);

        $this->assertSame(23, $process->getExitCode());
        $this->assertStringContainsString('"check_id":"obs.bootstrap.app_plane_network"', $combinedOutput);
        $this->assertStringContainsString('"status":"PASS"', $combinedOutput);
        $this->assertStringContainsString('BT_APP_PLANE_NETWORK_NAME=canonical-audit-visibility_app-plane', $dockerEnvOutput);
    }

    public function test_obs_apply_creates_the_default_app_plane_network_when_detected_candidates_are_incompatible(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $dockerEnvLog = $tempDir.'/docker-env.log';
        $fakeBin = $tempDir.'/fake-bin';
        mkdir($fakeBin, 0777, true);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "\$*" >> "{$dockerLog}"
if [[ "\${1:-}" == "compose" && "\${2:-}" == "-f" && "\${4:-}" == "config" ]]; then
  cat <<'JSON'
{"name":"jobs-borads","services":{"grafana":{"volumes":[{"type":"volume","source":"grafana-data","target":"/var/lib/grafana"}]}},"volumes":{"grafana-data":{"name":"jobs-borads_grafana-data"}}}
JSON
  exit 0
fi
if [[ "\${1:-}" == "volume" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_grafana-data" ]]; then
  exit 0
fi
if [[ "\${1:-}" == "run" ]]; then
  printf '[]'
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_app-plane" ]]; then
  exit 1
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "canonical-audit-visibility_app-plane" ]]; then
  cat <<'JSON'
[{"IPAM":{"Config":[{"Subnet":"192.168.147.0/24"}]}}]
JSON
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "-f" && "\${5:-}" == "canonical-audit-visibility_app-plane" ]]; then
  printf '192.168.147.0/24\n'
  exit 0
fi
if [[ "\${1:-}" == "inspect" && "\${2:-}" == "-f" && "\${4:-}" == "jobs-boards-nginx" ]]; then
  printf 'canonical-audit-visibility_app-plane\n'
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "create" && "\${3:-}" == "--driver" && "\${4:-}" == "bridge" && "\${5:-}" == "--subnet" && "\${6:-}" == "172.29.0.0/24" && "\${7:-}" == "jobs-borads_app-plane" ]]; then
  printf 'jobs-borads_app-plane\n'
  exit 0
fi
if [[ "\${1:-}" == "compose" && "\${4:-}" == "up" && "\${5:-}" == "-d" ]]; then
  printf 'BT_APP_PLANE_NETWORK_NAME=%s\n' "\${BT_APP_PLANE_NETWORK_NAME:-}" >> "{$dockerEnvLog}"
  exit 23
fi
exit 0
BASH);

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'apply'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $dockerEnvOutput = (string) @file_get_contents($dockerEnvLog);
        $dockerCommands = (string) @file_get_contents($dockerLog);

        $this->assertSame(23, $process->getExitCode());
        $this->assertStringContainsString('"check_id":"obs.bootstrap.app_plane_network"', $combinedOutput);
        $this->assertStringContainsString('"status":"PASS"', $combinedOutput);
        $this->assertStringContainsString('network create --driver bridge --subnet 172.29.0.0/24 jobs-borads_app-plane', $dockerCommands);
        $this->assertStringContainsString('BT_APP_PLANE_NETWORK_NAME=jobs-borads_app-plane', $dockerEnvOutput);
    }

    public function test_obs_apply_fails_before_compose_when_configured_app_plane_network_has_an_incompatible_subnet(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $fakeBin = $tempDir.'/fake-bin';
        mkdir($fakeBin, 0777, true);
        file_put_contents($tempDir.'/compose.obs.yml', "services: {}\n");

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "\$*" >> "{$dockerLog}"
if [[ "\${1:-}" == "compose" && "\${2:-}" == "-f" && "\${4:-}" == "config" ]]; then
  cat <<'JSON'
{"name":"jobs-borads","services":{"grafana":{"volumes":[{"type":"volume","source":"grafana-data","target":"/var/lib/grafana"}]}},"volumes":{"grafana-data":{"name":"jobs-borads_grafana-data"}}}
JSON
  exit 0
fi
if [[ "\${1:-}" == "volume" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_grafana-data" ]]; then
  exit 0
fi
if [[ "\${1:-}" == "run" ]]; then
  printf '[]'
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "custom-app-plane" ]]; then
  cat <<'JSON'
[{"IPAM":{"Config":[{"Subnet":"192.168.147.0/24"}]}}]
JSON
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "-f" && "\${5:-}" == "custom-app-plane" ]]; then
  printf '192.168.147.0/24\n'
  exit 0
fi
if [[ "\${1:-}" == "compose" && "\${4:-}" == "up" && "\${5:-}" == "-d" ]]; then
  exit 23
fi
exit 0
BASH);

        $process = $this->runScript(
            [$this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh', 'apply'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_OBS_FILE' => $tempDir.'/compose.obs.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
                'BT_OBS_GENERATED_ENV_FILE' => $tempDir.'/state/runtime/obs.generated.env',
                'BT_OBS_GENERATED_AUDIT_FILE' => $tempDir.'/state/runtime/obs.generated-secrets.jsonl',
                'BT_OBS_RENDERED_DIR' => $tempDir.'/state/rendered',
                'BT_APP_PLANE_NETWORK_NAME' => 'custom-app-plane',
                'MONITORING_ADMIN_USERNAME' => 'admin',
                'DB_DATABASE' => 'jobs_boards',
                'DB_USERNAME' => 'jobs_boards',
                'DB_PASSWORD' => 'postgres-secret',
                'CANONICAL_AUDIT_AUTH_SERVICE_SECRET' => str_repeat('c', 64),
                'MONITORING_PASSWORD' => $this->fixturePlainCredential('monitoring'),
                'GRAFANA_PASSWORD' => $this->fixturePlainCredential('grafana'),
                'PROMETHEUS_PASSWORD' => $this->fixturePlainCredential('prometheus'),
            ],
        );

        $combinedOutput = $process->getOutput().$process->getErrorOutput();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('"check_id":"obs.bootstrap.app_plane_network"', $combinedOutput);
        $this->assertStringContainsString('"status":"FAIL"', $combinedOutput);
        $this->assertStringContainsString('does not match required app-plane subnet 172.29.0.0/24', $combinedOutput);
        $this->assertStringNotContainsString(' up -d', (string) @file_get_contents($dockerLog));
    }

    public function test_app_compose_up_creates_the_default_external_app_plane_network_before_compose_up(): void
    {
        $tempDir = $this->makeTempDir();
        $dockerLog = $tempDir.'/docker.log';
        $dockerEnvLog = $tempDir.'/docker-env.log';
        $fakeBin = $tempDir.'/fake-bin';

        mkdir($fakeBin, 0777, true);
        file_put_contents($tempDir.'/compose.app.yml', "services: {}\n");

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "\$*" >> "{$dockerLog}"
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_app-plane" ]]; then
  exit 1
fi
if [[ "\${1:-}" == "inspect" && "\${2:-}" == "-f" ]]; then
  exit 1
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "ls" ]]; then
  printf 'bridge\n'
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "create" && "\${3:-}" == "--driver" && "\${4:-}" == "bridge" && "\${5:-}" == "--subnet" && "\${6:-}" == "172.29.0.0/24" && "\${7:-}" == "jobs-borads_app-plane" ]]; then
  printf 'jobs-borads_app-plane\n'
  exit 0
fi
if [[ "\${1:-}" == "compose" && "\${4:-}" == "up" && "\${5:-}" == "-d" ]]; then
  printf 'BT_APP_PLANE_NETWORK_NAME=%s\n' "\${BT_APP_PLANE_NETWORK_NAME:-}" >> "{$dockerEnvLog}"
  exit 0
fi
if [[ "\${1:-}" == "compose" && "\${4:-}" == "restart" && "\${5:-}" == "laravel.test" ]]; then
  printf 'BT_APP_PLANE_NETWORK_NAME=%s\n' "\${BT_APP_PLANE_NETWORK_NAME:-}" >> "{$dockerEnvLog}"
  exit 0
fi
if [[ "\${1:-}" == "compose" && "\${4:-}" == "up" && "\${5:-}" == "-d" && "\${6:-}" == "--no-deps" && "\${7:-}" == "--force-recreate" && "\${8:-}" == "nginx" ]]; then
  printf 'BT_APP_PLANE_NETWORK_NAME=%s\n' "\${BT_APP_PLANE_NETWORK_NAME:-}" >> "{$dockerEnvLog}"
  exit 0
fi
exit 0
BASH);

        $process = $this->runScript(
            [$this->repoRoot.'/ops/app/05-compose-up.sh'],
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_COMPOSE_APP_FILE' => $tempDir.'/compose.app.yml',
                'BT_STATE_DIR' => $tempDir.'/state',
                'BT_RUNTIME_DIR' => $tempDir.'/state/runtime',
            ],
        );

        $dockerCommands = (string) @file_get_contents($dockerLog);
        $dockerEnvOutput = (string) @file_get_contents($dockerEnvLog);

        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('network create --driver bridge --subnet 172.29.0.0/24 jobs-borads_app-plane', $dockerCommands);
        $this->assertStringContainsString('compose -f '.$tempDir.'/compose.app.yml up -d --build', $dockerCommands);
        $this->assertStringContainsString('compose -f '.$tempDir.'/compose.app.yml restart laravel.test', $dockerCommands);
        $this->assertStringContainsString('compose -f '.$tempDir.'/compose.app.yml up -d --no-deps --force-recreate nginx', $dockerCommands);
        $upOffset = strpos($dockerCommands, 'compose -f '.$tempDir.'/compose.app.yml up -d --build');
        $laravelRestartOffset = strpos($dockerCommands, 'compose -f '.$tempDir.'/compose.app.yml restart laravel.test');
        $restartOffset = strpos($dockerCommands, 'compose -f '.$tempDir.'/compose.app.yml up -d --no-deps --force-recreate nginx');
        $this->assertNotFalse($upOffset);
        $this->assertNotFalse($laravelRestartOffset);
        $this->assertNotFalse($restartOffset);
        $this->assertLessThan($laravelRestartOffset, $upOffset, 'laravel runtime refresh must happen after compose up so the built-in server is healthy before verification.');
        $this->assertLessThan($restartOffset, $laravelRestartOffset, 'nginx must be recreated after laravel restart so stale bind mounts are replaced after app recovery.');
        $this->assertStringContainsString('BT_APP_PLANE_NETWORK_NAME=jobs-borads_app-plane', $dockerEnvOutput);
    }

    public function test_common_bt_compose_exports_obs_generated_env_before_running_docker_compose_for_resolver_consumers_only(): void
    {
        $tempRoot = $this->makeTempDir();
        $dockerEnvLog = $tempRoot.'/docker-env.log';
        $fakeBin = $tempRoot.'/fake-bin';

        mkdir($fakeBin, 0777, true);
        mkdir($tempRoot.'/state/runtime', 0777, true);
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);

        file_put_contents(
            $tempRoot.'/state/runtime/obs.generated.env',
            ObsConfigContract::generatedEnvContents($tempRoot.'/state')
        );

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
if [[ "\${1:-}" == "compose" ]]; then
  printf 'PROMETHEUS_WEB_CONFIG_FILE=%s\n' "\${PROMETHEUS_WEB_CONFIG_FILE:-}" >> "{$dockerEnvLog}"
  printf 'GRAFANA_DATASOURCES_FILE=%s\n' "\${GRAFANA_DATASOURCES_FILE:-}" >> "{$dockerEnvLog}"
  printf 'GRAFANA_ADMIN_SECRET_FILE=%s\n' "\${GRAFANA_ADMIN_SECRET_FILE:-}" >> "{$dockerEnvLog}"
  exit 7
fi
exit 0
BASH);

        $process = new Process(
            ['bash', '-c', 'source ./ops/lib/common.sh && bt_compose ./compose.obs.yml ps'],
            $tempRoot,
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_STATE_DIR' => $tempRoot.'/state',
                'BT_RUNTIME_DIR' => $tempRoot.'/state/runtime',
            ],
            null,
            20,
        );
        $process->run();

        $dockerEnvOutput = (string) @file_get_contents($dockerEnvLog);

        $this->assertSame(7, $process->getExitCode());
        $this->assertStringContainsString('PROMETHEUS_WEB_CONFIG_FILE='.ObsConfigContract::derivedPath($tempRoot.'/state', 'PROMETHEUS_WEB_CONFIG_FILE'), $dockerEnvOutput);
        $this->assertStringContainsString('GRAFANA_DATASOURCES_FILE='.ObsConfigContract::derivedPath($tempRoot.'/state', 'GRAFANA_DATASOURCES_FILE'), $dockerEnvOutput);
        $this->assertStringContainsString('GRAFANA_ADMIN_SECRET_FILE='.ObsConfigContract::derivedPath($tempRoot.'/state', 'GRAFANA_ADMIN_SECRET_FILE'), $dockerEnvOutput);
    }

    public function test_common_bt_compose_auto_detects_and_exports_shared_app_plane_network_for_worktree_compose_consumers(): void
    {
        $tempRoot = $this->makeTempDir();
        $dockerEnvLog = $tempRoot.'/docker-env.log';
        $fakeBin = $tempRoot.'/fake-bin';

        mkdir($fakeBin, 0777, true);
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);
        file_put_contents(
            $tempRoot.'/compose.app.yml',
            <<<YAML
services: {}
networks:
  app-plane:
    external: true
    name: "\${BT_APP_PLANE_NETWORK_NAME:-\${COMPOSE_PROJECT_NAME:-jobs-borads}_app-plane}"
YAML
        );

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
if [[ "\${1:-}" == "inspect" && "\${2:-}" == "-f" && "\${4:-}" == "jobs-boards-nginx" ]]; then
  printf 'jobs-borads_app-plane\n'
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_app-plane" ]]; then
  cat <<'JSON'
[{"IPAM":{"Config":[{"Subnet":"172.29.0.0/24"}]}}]
JSON
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "-f" && "\${5:-}" == "jobs-borads_app-plane" ]]; then
  printf '172.29.0.0/24\n'
  exit 0
fi
if [[ "\${1:-}" == "compose" ]]; then
  printf 'BT_APP_PLANE_NETWORK_NAME=%s\n' "\${BT_APP_PLANE_NETWORK_NAME:-}" >> "{$dockerEnvLog}"
  exit 7
fi
exit 0
BASH);

        $process = new Process(
            ['bash', '-c', 'source ./ops/lib/common.sh && bt_compose ./compose.app.yml ps'],
            $tempRoot,
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
            ],
            null,
            20,
        );
        $process->run();

        $dockerEnvOutput = (string) @file_get_contents($dockerEnvLog);

        $this->assertSame(7, $process->getExitCode());
        $this->assertStringContainsString('BT_APP_PLANE_NETWORK_NAME=jobs-borads_app-plane', $dockerEnvOutput);
    }

    public function test_common_bt_compose_preserves_explicit_app_plane_network_export_over_auto_detection(): void
    {
        $tempRoot = $this->makeTempDir();
        $dockerEnvLog = $tempRoot.'/docker-env.log';
        $fakeBin = $tempRoot.'/fake-bin';

        mkdir($fakeBin, 0777, true);
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);
        file_put_contents(
            $tempRoot.'/compose.app.yml',
            <<<YAML
services: {}
networks:
  app-plane:
    external: true
    name: "\${BT_APP_PLANE_NETWORK_NAME:-\${COMPOSE_PROJECT_NAME:-jobs-borads}_app-plane}"
YAML
        );

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
if [[ "\${1:-}" == "inspect" && "\${2:-}" == "-f" && "\${4:-}" == "jobs-boards-nginx" ]]; then
  printf 'jobs-borads_app-plane\n'
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "jobs-borads_app-plane" ]]; then
  cat <<'JSON'
[{"IPAM":{"Config":[{"Subnet":"172.29.0.0/24"}]}}]
JSON
  exit 0
fi
if [[ "\${1:-}" == "network" && "\${2:-}" == "inspect" && "\${3:-}" == "-f" && "\${5:-}" == "jobs-borads_app-plane" ]]; then
  printf '172.29.0.0/24\n'
  exit 0
fi
if [[ "\${1:-}" == "compose" ]]; then
  printf 'BT_APP_PLANE_NETWORK_NAME=%s\n' "\${BT_APP_PLANE_NETWORK_NAME:-}" >> "{$dockerEnvLog}"
  exit 7
fi
exit 0
BASH);

        $process = new Process(
            ['bash', '-c', 'source ./ops/lib/common.sh && bt_compose ./compose.app.yml ps'],
            $tempRoot,
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_APP_PLANE_NETWORK_NAME' => 'explicit-app-plane',
            ],
            null,
            20,
        );
        $process->run();

        $dockerEnvOutput = (string) @file_get_contents($dockerEnvLog);

        $this->assertSame(7, $process->getExitCode());
        $this->assertStringContainsString('BT_APP_PLANE_NETWORK_NAME=explicit-app-plane', $dockerEnvOutput);
        $this->assertStringNotContainsString('BT_APP_PLANE_NETWORK_NAME=jobs-borads_app-plane', $dockerEnvOutput);
    }

    public function test_app_runtime_uses_php_fpm_foreground_instead_of_php_builtin_server_or_artisan_serve(): void
    {
        $dockerfileContents = file_get_contents($this->repoRoot.'/docker/Dockerfile.sail');
        $contents = file_get_contents($this->repoRoot.'/docker/supervisord.conf');

        $this->assertIsString($dockerfileContents);
        $this->assertIsString($contents);
        $this->assertStringContainsString('php8.5-fpm', $dockerfileContents);
        $this->assertStringContainsString('php-fpm8.5 -F', $contents);
        $this->assertStringNotContainsString('-S 0.0.0.0:80 /var/www/html/public/index.php', $contents);
        $this->assertStringNotContainsString('/var/www/html/artisan serve', $contents);
    }

    public function test_app_nginx_serves_laravel_via_fastcgi_front_controller_with_read_only_code_mount(): void
    {
        $composeContents = file_get_contents($this->repoRoot.'/compose.app.yml');
        $nginxContents = file_get_contents($this->repoRoot.'/docker/nginx/nginx.conf');

        $this->assertIsString($composeContents);
        $this->assertIsString($nginxContents);
        $this->assertStringContainsString('- ".:/var/www/html:ro"', $composeContents);
        $this->assertStringContainsString('default laravel.test:9000;', $nginxContents);
        $this->assertStringContainsString('root /var/www/html/public;', $nginxContents);
        $this->assertStringContainsString('try_files $uri $uri/ /index.php?$query_string;', $nginxContents);
        $this->assertStringContainsString('location = /index.php {', $nginxContents);
        $this->assertStringContainsString('fastcgi_pass $php_upstream;', $nginxContents);
        $this->assertStringContainsString('fastcgi_param SCRIPT_FILENAME /var/www/html/public/index.php;', $nginxContents);
        $this->assertStringNotContainsString('server laravel.test:80;', $nginxContents);
    }

    public function test_app_runtime_healthcheck_probes_php_fpm_socket_without_compose_interpolation_drift(): void
    {
        $composeContents = file_get_contents($this->repoRoot.'/compose.app.yml');

        $this->assertIsString($composeContents);
        $this->assertStringContainsString(
            '\'php -r \'\'$$socket=@fsockopen("127.0.0.1", 9000); if (! $$socket) { exit(1); } fclose($$socket);\'\'',
            $composeContents
        );
        $this->assertStringNotContainsString('php artisan route:list >/dev/null 2>&1 || exit 1', $composeContents);
    }

    public function test_common_bt_compose_does_not_override_explicit_runtime_env_exports_for_resolver_consumers_only(): void
    {
        $tempRoot = $this->makeTempDir();
        $dockerEnvLog = $tempRoot.'/docker-env.log';
        $fakeBin = $tempRoot.'/fake-bin';
        $explicitPrometheusPath = $tempRoot.'/explicit/prometheus.web-config.yml';
        $explicitGrafanaDatasourcePath = $tempRoot.'/explicit/grafana.datasources.yml';
        $explicitGrafanaPath = $tempRoot.'/explicit/grafana-admin-secret';

        mkdir($fakeBin, 0777, true);
        mkdir($tempRoot.'/state/runtime', 0777, true);
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);

        file_put_contents(
            $tempRoot.'/state/runtime/obs.generated.env',
            ObsConfigContract::generatedEnvContents($tempRoot.'/state')
        );

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
if [[ "\${1:-}" == "compose" ]]; then
  printf 'PROMETHEUS_WEB_CONFIG_FILE=%s\n' "\${PROMETHEUS_WEB_CONFIG_FILE:-}" >> "{$dockerEnvLog}"
  printf 'GRAFANA_DATASOURCES_FILE=%s\n' "\${GRAFANA_DATASOURCES_FILE:-}" >> "{$dockerEnvLog}"
  printf 'GRAFANA_ADMIN_SECRET_FILE=%s\n' "\${GRAFANA_ADMIN_SECRET_FILE:-}" >> "{$dockerEnvLog}"
  exit 7
fi
exit 0
BASH);

        $process = new Process(
            ['bash', '-c', 'source ./ops/lib/common.sh && bt_compose ./compose.obs.yml ps'],
            $tempRoot,
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_STATE_DIR' => $tempRoot.'/state',
                'BT_RUNTIME_DIR' => $tempRoot.'/state/runtime',
                'PROMETHEUS_WEB_CONFIG_FILE' => $explicitPrometheusPath,
                'GRAFANA_DATASOURCES_FILE' => $explicitGrafanaDatasourcePath,
                'GRAFANA_ADMIN_SECRET_FILE' => $explicitGrafanaPath,
            ],
            null,
            20,
        );
        $process->run();

        $dockerEnvOutput = (string) @file_get_contents($dockerEnvLog);

        $this->assertSame(7, $process->getExitCode());
        $this->assertStringContainsString("PROMETHEUS_WEB_CONFIG_FILE={$explicitPrometheusPath}", $dockerEnvOutput);
        $this->assertStringContainsString("GRAFANA_DATASOURCES_FILE={$explicitGrafanaDatasourcePath}", $dockerEnvOutput);
        $this->assertStringContainsString("GRAFANA_ADMIN_SECRET_FILE={$explicitGrafanaPath}", $dockerEnvOutput);
    }

    public function test_common_bt_compose_prefers_generated_obs_runtime_values_over_repo_env_defaults_for_resolver_consumers_only(): void
    {
        $tempRoot = $this->makeTempDir();
        $dockerEnvLog = $tempRoot.'/docker-env.log';
        $fakeBin = $tempRoot.'/fake-bin';
        $repoEnvPrometheusPath = $tempRoot.'/repo-env/prometheus.web-config.yml';
        $repoEnvGrafanaDatasourcePath = $tempRoot.'/repo-env/grafana.datasources.yml';
        $repoEnvGrafanaPath = $tempRoot.'/repo-env/grafana-admin-secret';
        $generatedPrometheusPath = $tempRoot.'/state/rendered/prometheus.web-config.yml';
        $generatedGrafanaDatasourcePath = $tempRoot.'/state/rendered/grafana.datasources.yml';
        $generatedGrafanaPath = $tempRoot.'/state/runtime/grafana-admin-secret';

        mkdir($fakeBin, 0777, true);
        mkdir($tempRoot.'/state/runtime', 0777, true);
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);

        file_put_contents(
            $tempRoot.'/.env',
            "PROMETHEUS_WEB_CONFIG_FILE={$repoEnvPrometheusPath}\n".
            "GRAFANA_DATASOURCES_FILE={$repoEnvGrafanaDatasourcePath}\n".
            "GRAFANA_ADMIN_SECRET_FILE={$repoEnvGrafanaPath}\n"
        );

        file_put_contents(
            $tempRoot.'/state/runtime/obs.generated.env',
            ObsConfigContract::generatedEnvContents($tempRoot.'/state')
        );

        $this->writeExecutable($fakeBin.'/docker', <<<BASH
#!/usr/bin/env bash
set -euo pipefail
if [[ "\${1:-}" == "compose" ]]; then
  printf 'PROMETHEUS_WEB_CONFIG_FILE=%s\n' "\${PROMETHEUS_WEB_CONFIG_FILE:-}" >> "{$dockerEnvLog}"
  printf 'GRAFANA_DATASOURCES_FILE=%s\n' "\${GRAFANA_DATASOURCES_FILE:-}" >> "{$dockerEnvLog}"
  printf 'GRAFANA_ADMIN_SECRET_FILE=%s\n' "\${GRAFANA_ADMIN_SECRET_FILE:-}" >> "{$dockerEnvLog}"
  exit 7
fi
exit 0
BASH);

        $process = new Process(
            ['bash', '-c', 'source ./ops/lib/common.sh && bt_compose ./compose.obs.yml ps'],
            $tempRoot,
            [
                'PATH' => $fakeBin.':'.getenv('PATH'),
                'BT_STATE_DIR' => $tempRoot.'/state',
                'BT_RUNTIME_DIR' => $tempRoot.'/state/runtime',
            ],
            null,
            20,
        );
        $process->run();

        $dockerEnvOutput = (string) @file_get_contents($dockerEnvLog);

        $this->assertSame(7, $process->getExitCode());
        $this->assertStringContainsString("PROMETHEUS_WEB_CONFIG_FILE={$generatedPrometheusPath}", $dockerEnvOutput);
        $this->assertStringContainsString("GRAFANA_DATASOURCES_FILE={$generatedGrafanaDatasourcePath}", $dockerEnvOutput);
        $this->assertStringContainsString("GRAFANA_ADMIN_SECRET_FILE={$generatedGrafanaPath}", $dockerEnvOutput);
        $this->assertStringNotContainsString("PROMETHEUS_WEB_CONFIG_FILE={$repoEnvPrometheusPath}", $dockerEnvOutput);
        $this->assertStringNotContainsString("GRAFANA_DATASOURCES_FILE={$repoEnvGrafanaDatasourcePath}", $dockerEnvOutput);
        $this->assertStringNotContainsString("GRAFANA_ADMIN_SECRET_FILE={$repoEnvGrafanaPath}", $dockerEnvOutput);
    }

    public function test_crowdsec_degraded_smoke_forwards_app_compose_to_nested_runner_verify(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/smoke/crowdsec-degraded.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('BT_COMPOSE_APP_FILE="${APP_COMPOSE_FILE}" "${RUNNER}" verify > "${tmp_output}" || true', $contents);
    }

    public function test_app_verify_extracts_crowdsec_mode_without_gnu_awk_case_insensitive_extensions(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-app.sh');

        $this->assertIsString($contents);
        $this->assertStringNotContainsString('IGNORECASE=1', $contents);
        $this->assertStringContainsString("grep -i '^x-crowdsec-mode:'", $contents);
    }

    public function test_app_verify_skips_host_port_exposure_contract_outside_linux_vm_runtime(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-app.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('ROOT_ENV_FILE="${BT_ROOT_ENV_FILE:-${SCRIPT_DIR}/../../.env}"', $contents);
        $this->assertStringContainsString('bt_export_env_file_if_unset "${ROOT_ENV_FILE}"', $contents);
        $this->assertStringContainsString('app.host.local_ports', $contents);
        $this->assertStringContainsString('BT_STATUS_SKIPPED', $contents);
        $this->assertStringContainsString('Linux VM host exposure evidence is unavailable in this runtime.', $contents);
    }

    public function test_obs_bootstrap_avoids_bash4_lowercase_expansion_in_runtime_prepare_flow(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh');

        $this->assertIsString($contents);
        $this->assertStringNotContainsString('${target_key,,}', $contents);
    }

    public function test_obs_apply_waits_for_grafana_and_auth_service_health_before_verifying(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('bt_compose "${BT_COMPOSE_OBS_FILE}" up -d --build', $contents);
        $this->assertStringContainsString('bt_wait_for_container_state "${BT_COMPOSE_OBS_FILE}" auth-service healthy "${OBS_WAIT_TIMEOUT_SECONDS}" || true', $contents);
        $this->assertStringContainsString('bt_wait_for_container_state "${BT_COMPOSE_OBS_FILE}" grafana healthy "${OBS_WAIT_TIMEOUT_SECONDS}" || true', $contents);
        $this->assertStringContainsString('bt_wait_for_container_state "${BT_COMPOSE_OBS_FILE}" prometheus healthy "${OBS_WAIT_TIMEOUT_SECONDS}" || true', $contents);
    }

    public function test_obs_grafana_alias_detection_uses_python3_in_the_helper_container(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('python3 -c "${helper_script}"', $contents);
        $this->assertStringNotContainsString('python -c "${helper_script}"', $contents);
    }

    public function test_obs_required_env_preflight_covers_compose_interpolation_contract_inputs(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-obs.sh');

        $this->assertIsString($contents);
        $this->assertMatchesRegularExpression('/local required=\\((?:(?!\\)\\n).)*"DB_DATABASE"/s', $contents);
        $this->assertMatchesRegularExpression('/local required=\\((?:(?!\\)\\n).)*"DB_USERNAME"/s', $contents);
        $this->assertMatchesRegularExpression('/local required=\\((?:(?!\\)\\n).)*"CANONICAL_AUDIT_AUTH_SERVICE_SECRET"/s', $contents);
        $this->assertMatchesRegularExpression('/local required=\\((?:(?!\\)\\n).)*"GRAFANA_POSTGRES_SECRET"/s', $contents);
    }

    public function test_app_bootstrap_avoids_bash4_mapfile_in_local_exposure_verifier(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-app.sh');

        $this->assertIsString($contents);
        $this->assertStringNotContainsString('mapfile -t listeners', $contents);
    }

    public function test_app_bootstrap_derives_frontdoor_probe_target_from_configured_https_binding_instead_of_hardcoded_443(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-app.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('app_frontdoor_https_url()', $contents);
        $this->assertStringContainsString('app_frontdoor_server_name()', $contents);
        $this->assertStringContainsString('app_frontdoor_published_ports()', $contents);
        $this->assertStringContainsString('--resolve "${server_name}:${port}:${origin_host}"', $contents);
        $this->assertStringContainsString('"https://${server_name}:${port}/up"', $contents);
        $this->assertStringNotContainsString('https://127.0.0.1/up', $contents);
        $this->assertStringNotContainsString('for port in 80 443; do', $contents);
    }

    public function test_app_health_probe_uses_configured_http_binding_for_stable_up_checks(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-app.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('APP_HEALTH_PROBE_TIMEOUT_SECONDS="${BT_APP_HEALTH_PROBE_TIMEOUT_SECONDS:-420}"', $contents);
        $this->assertStringContainsString('app_health_binding()', $contents);
        $this->assertStringContainsString('app_health_host()', $contents);
        $this->assertStringContainsString('app_health_port()', $contents);
        $this->assertStringContainsString('"http://${origin_host}:${port}/up"', $contents);
        $this->assertStringContainsString('deadline=$((SECONDS + APP_HEALTH_PROBE_TIMEOUT_SECONDS))', $contents);
        $this->assertStringContainsString('while (( SECONDS < deadline )); do', $contents);
        $this->assertStringContainsString('sleep 1', $contents);
        $this->assertStringNotContainsString('curl -fsS --resolve "${server_name}:${port}:${origin_host}" -o /dev/null -w \'%{http_code}\'', $contents);
    }

    public function test_app_bootstrap_materializes_nginx_ssl_runtime_before_compose_apply(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-app.sh');

        $this->assertIsString($contents);

        $sslPreparePos = strpos($contents, '"${SCRIPT_DIR}/bootstrap-nginx-ssl.sh" prepare');
        $composeApplyPos = strpos($contents, '"${SCRIPT_DIR}/../app/05-compose-up.sh"');

        $this->assertNotFalse($sslPreparePos, 'bootstrap-app.sh should prepare nginx SSL runtime before compose apply.');
        $this->assertNotFalse($composeApplyPos, 'bootstrap-app.sh should still delegate app compose apply to 05-compose-up.sh.');
        $this->assertLessThan($composeApplyPos, $sslPreparePos, 'bootstrap-app.sh should materialize nginx SSL runtime before starting the app-plane stack.');
    }

    public function test_https_nginx_server_keeps_a_dedicated_up_probe_location_instead_of_only_the_generic_route_handler(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/nginx/nginx.conf');

        $this->assertIsString($contents);
        $this->assertSame(2, substr_count($contents, 'location /up {'));
        $this->assertMatchesRegularExpression('/listen 443 ssl;.*?include \/etc\/nginx\/includes\/\*\.conf;.*?location \/up \{\s+try_files \$uri \/index\.php\?\$query_string;\s+\}/s', $contents);
    }

    public function test_monitoring_auth_static_routes_preserve_prefixed_paths_when_proxying_to_auth_service(): void
    {
        $contents = file_get_contents($this->repoRoot.'/docker/nginx/nginx.conf');

        $this->assertIsString($contents);
        $this->assertStringContainsString('set $monitoring_auth_assets_upstream http://auth-service:3000;', $contents);
        $this->assertStringContainsString('set $monitoring_auth_icons_upstream http://auth-service:3000;', $contents);
        $this->assertMatchesRegularExpression('/location \^~ \/monitoring\/assets\/ \{\s+limit_req zone=static burst=40 nodelay;\s+proxy_pass \$monitoring_auth_assets_upstream;\s+/s', $contents);
        $this->assertMatchesRegularExpression('/location \^~ \/monitoring\/icons\/ \{\s+limit_req zone=static burst=40 nodelay;\s+proxy_pass \$monitoring_auth_icons_upstream;\s+/s', $contents);
    }

    public function test_honeypot_integration_probe_uses_configured_https_binding_instead_of_assuming_port_443(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/host/04-honeypot-lite.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('binding="${APP_SSL_PORT:-443}"', $contents);
        $this->assertStringContainsString('https://${host}:${port}/.env', $contents);
        $this->assertStringNotContainsString('https://127.0.0.1/.env', $contents);
    }

    public function test_app_bootstrap_can_skip_shared_host_local_port_verification_via_explicit_flag(): void
    {
        $contents = file_get_contents($this->repoRoot.'/ops/bootstrap/bootstrap-app.sh');

        $this->assertIsString($contents);
        $this->assertStringContainsString('[[ "${BT_SKIP_HOST_LOCAL_PORTS_CHECK:-false}" == "true" ]] && return 1', $contents);
    }

    public function test_top_level_runner_emits_fail_summary_when_child_bootstrap_exits_before_plane_summary(): void
    {
        $tempRoot = $this->makeTempDir();

        $this->writeExecutable(
            $tempRoot.'/setup-blue-team-vm.sh',
            (string) file_get_contents($this->repoRoot.'/setup-blue-team-vm.sh'),
        );
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-host.sh', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-obs.sh', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-app.sh', "#!/usr/bin/env bash\nexit 2\n");
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);
        file_put_contents($tempRoot.'/compose.app.yml', "services: {}\n");
        file_put_contents($tempRoot.'/compose.obs.yml', "services: {}\n");

        $process = $this->runScript(
            [$tempRoot.'/setup-blue-team-vm.sh', 'app'],
            [
                'BT_DRY_RUN' => '1',
            ],
        );

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $planeSummary = $this->findJsonRecord($combinedOutput, 'plane_summary', 'app');
        $overallSummary = $this->findJsonRecord($combinedOutput, 'overall_summary', 'overall');

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertSame('plane_summary', $planeSummary['record_type'] ?? null);
        $this->assertSame('app', $planeSummary['plane'] ?? null);
        $this->assertSame('FAIL', $planeSummary['status'] ?? null);
        $this->assertArrayHasKey('message', $planeSummary);
        $this->assertArrayHasKey('remediation_hint', $planeSummary);
        $this->assertStringContainsString('exited before emitting a structured plane summary', $planeSummary['message'] ?? '');
        $this->assertSame('overall_summary', $overallSummary['record_type'] ?? null);
        $this->assertSame('overall', $overallSummary['plane'] ?? null);
        $this->assertSame('FAIL', $overallSummary['status'] ?? null);
    }

    public function test_top_level_verify_preserves_host_failure_exit_when_child_verify_exits_before_plane_summary(): void
    {
        $tempRoot = $this->makeTempDir();
        $fakeBin = $tempRoot.'/fake-bin';
        mkdir($fakeBin, 0777, true);

        $this->writeExecutable(
            $tempRoot.'/setup-blue-team-vm.sh',
            (string) file_get_contents($this->repoRoot.'/setup-blue-team-vm.sh'),
        );
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-host.sh', "#!/usr/bin/env bash\nexit 2\n");
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-app.sh', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-obs.sh', "#!/usr/bin/env bash\nexit 0\n");
        file_put_contents($tempRoot.'/compose.app.yml', "services: {}\n");
        file_put_contents($tempRoot.'/compose.obs.yml', "services: {}\n");
        $this->writeExecutable($fakeBin.'/docker', "#!/usr/bin/env bash\nexit 0\n");

        $process = new Process(
            [$tempRoot.'/setup-blue-team-vm.sh', 'verify'],
            $tempRoot,
            [
                'BT_DRY_RUN' => '1',
                'PATH' => $fakeBin.':'.getenv('PATH'),
            ],
            null,
            20,
        );
        $process->run();

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $hostSummary = $this->findJsonRecord($combinedOutput, 'plane_summary', 'host');
        $overallSummary = $this->findJsonRecord($combinedOutput, 'overall_summary', 'overall');

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertSame('plane_summary', $hostSummary['record_type'] ?? null);
        $this->assertSame('host', $hostSummary['plane'] ?? null);
        $this->assertSame('FAIL', $hostSummary['status'] ?? null);
        $this->assertStringContainsString('Host bootstrap verify exited before emitting a structured plane summary.', $hostSummary['message'] ?? '');
        $this->assertStringNotContainsString('completed without emitting a structured plane summary', $hostSummary['message'] ?? '');
        $this->assertSame('overall_summary', $overallSummary['record_type'] ?? null);
        $this->assertSame('FAIL', $overallSummary['status'] ?? null);
    }

    public function test_top_level_verify_on_non_linux_runtime_points_to_child_plane_verifiers_for_local_evidence(): void
    {
        $tempRoot = $this->makeTempDir();
        $fakeBin = $tempRoot.'/fake-bin';
        mkdir($fakeBin, 0777, true);

        $this->writeExecutable(
            $tempRoot.'/setup-blue-team-vm.sh',
            (string) file_get_contents($this->repoRoot.'/setup-blue-team-vm.sh'),
        );
        ObsTestFixtures::installCommonLibFixture($this->repoRoot, $tempRoot);
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-host.sh', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-app.sh', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($tempRoot.'/ops/bootstrap/bootstrap-obs.sh', "#!/usr/bin/env bash\nexit 0\n");
        file_put_contents($tempRoot.'/compose.app.yml', "services: {}\n");
        file_put_contents($tempRoot.'/compose.obs.yml', "services: {}\n");

        $this->writeExecutable($fakeBin.'/docker', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($fakeBin.'/git', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($fakeBin.'/uname', "#!/usr/bin/env bash\necho Darwin\n");

        $process = new Process(
            [$tempRoot.'/setup-blue-team-vm.sh', 'verify'],
            $tempRoot,
            ['PATH' => $fakeBin.':'.getenv('PATH')],
            null,
            20,
        );
        $process->run();

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        $kernelCheck = $this->findJsonRecord($combinedOutput, 'check', 'overall', 'overall.runtime.kernel_read_only_support');

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertSame('FAIL', $kernelCheck['status'] ?? null);
        $this->assertStringContainsString('Use a Linux VM with kernel 5.12 or newer for top-level verify.', $kernelCheck['remediation_hint'] ?? '');
        $this->assertStringContainsString('./ops/bootstrap/bootstrap-app.sh verify', $kernelCheck['remediation_hint'] ?? '');
        $this->assertStringContainsString('./ops/bootstrap/bootstrap-obs.sh verify', $kernelCheck['remediation_hint'] ?? '');
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir().'/jobs-boards-shell-'.bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);

        return $dir;
    }

    private function makeFakeDockerBin(string $tempDir, string $dockerLog): string
    {
        $binDir = $tempDir.'/fake-bin';
        mkdir($binDir, 0777, true);

        $script = <<<BASH
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "\$*" >> "{$dockerLog}"
if [[ "\${1:-}" == "compose" ]]; then
  exit 99
fi
exit 0
BASH;

        $this->writeExecutable($binDir.'/docker', $script);

        return $binDir;
    }

    private function fixturePlainCredential(string $scope): string
    {
        return "fixture-{$scope}-value";
    }

    private function fixtureGrafanaAdminSecretContents(): string
    {
        return "fixture-admin-file\n";
    }

    /**
     * @param array<string> $command
     * @param array<string, string> $env
     */
    private function runScript(array $command, array $env): Process
    {
        $process = new Process($command, $this->repoRoot, $env, null, 20);
        $process->run();

        return $process;
    }

    private function writeExecutable(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($path, $contents);
        chmod($path, 0755);
    }

    /**
     * @param list<array{org_id:int,name:string,uid:string}> $rows
     */
    private function createGrafanaDatasourceDb(string $path, array $rows): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $db = new \PDO('sqlite:'.$path);
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE data_source (id INTEGER PRIMARY KEY AUTOINCREMENT, org_id INTEGER NOT NULL, name TEXT NOT NULL, uid TEXT NOT NULL)');

        foreach ($rows as $row) {
            $statement = $db->prepare('INSERT INTO data_source (org_id, name, uid) VALUES (:org_id, :name, :uid)');
            $statement->bindValue(':org_id', $row['org_id'], \PDO::PARAM_INT);
            $statement->bindValue(':name', $row['name'], \PDO::PARAM_STR);
            $statement->bindValue(':uid', $row['uid'], \PDO::PARAM_STR);
            $statement->execute();
        }

        $db = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function findJsonRecord(string $output, string $recordType, string $plane, ?string $checkId = null): array
    {
        foreach (preg_split('/\R/', $output) as $line) {
            if ($line === '') {
                continue;
            }

            $record = json_decode($line, true);
            if (! is_array($record)) {
                continue;
            }

            if (($record['record_type'] ?? null) !== $recordType || ($record['plane'] ?? null) !== $plane) {
                continue;
            }

            if ($checkId !== null && ($record['check_id'] ?? null) !== $checkId) {
                continue;
            }

            if (($record['record_type'] ?? null) === $recordType && ($record['plane'] ?? null) === $plane) {
                return $record;
            }
        }

        $suffix = $checkId === null ? '' : " and check_id {$checkId}";
        $this->fail("Did not find {$recordType} record for plane {$plane}{$suffix}");
    }

    /**
     * @return array<string, mixed>
     */
    private function findGeneratedSecretAuditRecord(string $path, string $targetField): array
    {
        $contents = @file_get_contents($path);
        if (! is_string($contents)) {
            $this->fail("Did not find generated secret audit file at {$path}");
        }

        foreach (preg_split('/\R/', $contents) as $line) {
            if ($line === '') {
                continue;
            }

            $record = json_decode($line, true);
            if (! is_array($record)) {
                continue;
            }

            if (($record['record_type'] ?? null) !== 'generated_secret') {
                continue;
            }

            if (($record['target_field'] ?? null) === $targetField) {
                return $record;
            }
        }

        $this->fail("Did not find generated_secret audit record for {$targetField}");
    }
}
