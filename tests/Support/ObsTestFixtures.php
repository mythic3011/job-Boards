<?php

declare(strict_types=1);

namespace Tests\Support;

final class ObsTestFixtures
{
    public static function installCommonLibFixture(string $repoRoot, string $tempRoot): void
    {
        $commonPath = $tempRoot.'/ops/lib/common.sh';
        $configContractLibPath = $tempRoot.'/ops/lib/config-contract.sh';
        $resolverPath = $tempRoot.'/ops/bin/resolve-config-contract';
        $manifestPath = $tempRoot.'/ops/config/config-contract.yml';

        self::ensureDirectory(dirname($commonPath));
        self::ensureDirectory(dirname($resolverPath));
        self::ensureDirectory(dirname($manifestPath));

        copy($repoRoot.'/ops/lib/common.sh', $commonPath);
        copy($repoRoot.'/ops/lib/config-contract.sh', $configContractLibPath);
        copy($repoRoot.'/ops/bin/resolve-config-contract', $resolverPath);
        copy($repoRoot.'/ops/config/config-contract.yml', $manifestPath);

        chmod($commonPath, 0755);
        chmod($configContractLibPath, 0755);
        chmod($resolverPath, 0755);
    }

    public static function copyInstallLayer(string $repoRoot, string $tempRoot): void
    {
        $source = $repoRoot.'/ops/install';
        if (! is_dir($source)) {
            throw new \RuntimeException('Missing install layer: '.$source);
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $relative = ltrim(substr($file->getPathname(), strlen(rtrim($source, '/'))), '/');
            $target = $tempRoot.'/ops/install/'.$relative;
            self::ensureDirectory(dirname($target));
            copy($file->getPathname(), $target);
        }
    }

    public static function copyBootstrapEnvLayer(string $repoRoot, string $tempRoot): void
    {
        $source = $repoRoot.'/ops/bootstrap-env';
        if (! is_dir($source)) {
            throw new \RuntimeException('Missing bootstrap env layer: '.$source);
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $relative = ltrim(substr($file->getPathname(), strlen(rtrim($source, '/'))), '/');
            $target = $tempRoot.'/ops/bootstrap-env/'.$relative;
            self::ensureDirectory(dirname($target));
            copy($file->getPathname(), $target);
        }
    }

    public static function bootstrapEnvSource(string $repoRoot): string
    {
        $paths = array_merge(
            [$repoRoot.'/bootstrap-env.sh'],
            [
                $repoRoot.'/ops/bootstrap-env/prepare.sh',
                $repoRoot.'/ops/bootstrap-env/secrets.sh',
                $repoRoot.'/ops/bootstrap-env/secrets-run.sh',
                $repoRoot.'/ops/bootstrap-env/ports.sh',
                $repoRoot.'/ops/bootstrap-env/network.sh',
                $repoRoot.'/ops/bootstrap-env/audit.sh',
                $repoRoot.'/ops/bootstrap-env/audit-run.sh',
                $repoRoot.'/ops/bootstrap-env/prepare.py',
            ]
        );

        $chunks = [];
        foreach ($paths as $path) {
            $contents = file_get_contents($path);
            if (! is_string($contents)) {
                throw new \RuntimeException('Unreadable bootstrap env layer file: '.$path);
            }
            $chunks[] = $contents;
        }

        return implode("\n", $chunks);
    }

    public static function installLayerSource(string $repoRoot): string
    {
        $paths = array_merge(
            [$repoRoot.'/install.sh', $repoRoot.'/ops/install/lib.sh'],
            glob($repoRoot.'/ops/install/lib/*.sh') ?: [],
            glob($repoRoot.'/ops/install/cmd/*.sh') ?: []
        );
        sort($paths);

        $chunks = [];
        foreach ($paths as $path) {
            $contents = file_get_contents($path);
            if (! is_string($contents)) {
                throw new \RuntimeException('Unreadable install layer file: '.$path);
            }
            $chunks[] = $contents;
        }

        return implode("\n", $chunks);
    }

    public static function installBootstrapObsFixture(string $repoRoot, string $tempRoot): string
    {
        $scriptPath = $tempRoot.'/ops/bootstrap/bootstrap-obs.sh';
        $datasourceTemplatePath = $tempRoot.'/docker/grafana/provisioning/datasources/datasources.yaml';

        self::ensureDirectory(dirname($scriptPath));
        self::ensureDirectory(dirname($datasourceTemplatePath));

        copy($repoRoot.'/ops/bootstrap/bootstrap-obs.sh', $scriptPath);
        self::installCommonLibFixture($repoRoot, $tempRoot);
        copy($repoRoot.'/docker/grafana/provisioning/datasources/datasources.yaml', $datasourceTemplatePath);

        chmod($scriptPath, 0755);

        return $scriptPath;
    }

    public static function bootstrapObsGeneratedEnvScript(string $stateDir): string
    {
        $generatedEnv = ObsConfigContract::generatedEnvContents($stateDir);

        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail
mkdir -p "\${BT_RUNTIME_DIR}" "\${BT_STATE_DIR}/rendered"
cat > "\${BT_RUNTIME_DIR}/obs.generated.env" <<'EOF'
{$generatedEnv}
EOF
exit 0
BASH;
    }

    public static function materializeProofObsArtifacts(string $stateDir, string $sessionSecret, string $grafanaSecretContents): void
    {
        $obsPaths = ObsConfigContract::derivedPaths($stateDir);

        self::ensureDirectory(dirname($obsPaths['GRAFANA_ADMIN_SECRET_FILE']));
        self::ensureDirectory(dirname($obsPaths['PROMETHEUS_WEB_CONFIG_FILE']));

        file_put_contents($obsPaths['GRAFANA_ADMIN_SECRET_FILE'], $grafanaSecretContents);
        file_put_contents($obsPaths['PROMETHEUS_WEB_CONFIG_FILE'], "basic_auth_users:\n  admin: \"hidden\"\n");
        file_put_contents(
            $stateDir.'/runtime/obs.generated.env',
            ObsConfigContract::generatedEnvContents($stateDir, [
                'SESSION_SECRET' => $sessionSecret,
                'MONITORING_PASSWORD_HASH' => '$2y$12$aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
                'PROMETHEUS_PASSWORD_HASH' => '$2y$12$bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            ]),
        );
    }

    private static function ensureDirectory(string $path): void
    {
        if (! is_dir($path)) {
            mkdir($path, 0777, true);
        }
    }
}
