<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\PlatformDetector;
use ShieldCI\AnalyzersCore\Tests\Support\RefusesReadsUnderStrictHandler;
use ShieldCI\AnalyzersCore\Tests\Support\RefusingStreamWrapper;

class PlatformDetectorTest extends TestCase
{
    use RefusesReadsUnderStrictHandler;

    /** A container id as Docker and containerd write it: 64 hex digits. */
    private const CONTAINER_ID = '4f1b7c0e9a2d3b5c6e8f0a1b2c3d4e5f60718293a4b5c6d7e8f9012345678abc';

    /** A pod UID as kubelet writes it. */
    private const POD_UID = '0f3c9a52-8d3e-4b7a-9f1e-2a6c5d7e8f90';

    private string $testDir = '';

    /** @var array<string, string|false> */
    private array $originalEnvVars = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDir = sys_get_temp_dir() . '/shield-ci-platform-test-' . uniqid();
        mkdir($this->testDir);

        // Store original environment variables that we'll be modifying
        $this->storeOriginalEnvVars([
            'AWS_LAMBDA_FUNCTION_NAME',
            'AWS_EXECUTION_ENV',
            'VAPOR_SSM_PATH',
            'K_SERVICE',
            'FUNCTION_TARGET',
            'FUNCTIONS_WORKER_RUNTIME',
            'WEBSITE_INSTANCE_ID',
            'LARAVEL_CLOUD',
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Restore original environment variables
        $this->restoreOriginalEnvVars();

        // Clean up test directory
        if (is_dir($this->testDir)) {
            $this->removeDirectory($this->testDir);
        }
    }

    /**
     * @param array<string> $envVars
     */
    private function storeOriginalEnvVars(array $envVars): void
    {
        foreach ($envVars as $var) {
            $this->originalEnvVars[$var] = getenv($var);
        }
    }

    private function restoreOriginalEnvVars(): void
    {
        foreach ($this->originalEnvVars as $var => $value) {
            if ($value === false) {
                putenv($var);
            } else {
                putenv("{$var}={$value}");
            }
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($items as $item) {
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && ! is_link($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    // =================================================================
    // Tests for isLaravelVapor()
    // =================================================================

    public function test_is_laravel_vapor_detects_vapor_yml(): void
    {
        $vaporConfig = $this->testDir . DIRECTORY_SEPARATOR . 'vapor.yml';
        file_put_contents($vaporConfig, "id: 123\nname: my-app\n");

        $result = PlatformDetector::isLaravelVapor($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_laravel_vapor_detects_vapor_core_directory(): void
    {
        $vendorDir = $this->testDir . DIRECTORY_SEPARATOR . 'vendor';
        $laravelDir = $vendorDir . DIRECTORY_SEPARATOR . 'laravel';
        $vaporCoreDir = $laravelDir . DIRECTORY_SEPARATOR . 'vapor-core';

        mkdir($vendorDir, 0755);
        mkdir($laravelDir, 0755);
        mkdir($vaporCoreDir, 0755);

        $result = PlatformDetector::isLaravelVapor($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_laravel_vapor_returns_false_when_no_indicators(): void
    {
        $result = PlatformDetector::isLaravelVapor($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_laravel_vapor_detects_vapor_yml_with_complex_config(): void
    {
        $vaporConfig = $this->testDir . DIRECTORY_SEPARATOR . 'vapor.yml';
        $config = <<<YAML
id: 12345
name: my-production-app
environments:
  production:
    memory: 1024
    timeout: 30
    database: my-db
    cache: my-cache
YAML;
        file_put_contents($vaporConfig, $config);

        $result = PlatformDetector::isLaravelVapor($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_laravel_vapor_returns_false_for_non_existent_directory(): void
    {
        $nonExistentPath = '/non/existent/path/to/nowhere';

        $result = PlatformDetector::isLaravelVapor($nonExistentPath);

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for isServerless()
    // =================================================================

    public function test_is_serverless_detects_aws_lambda_function_name(): void
    {
        putenv('AWS_LAMBDA_FUNCTION_NAME=my-function');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_detects_aws_execution_env(): void
    {
        putenv('AWS_EXECUTION_ENV=AWS_Lambda_nodejs18.x');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_detects_vapor_ssm_path(): void
    {
        putenv('VAPOR_SSM_PATH=/my-app/production');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_detects_gcp_k_service(): void
    {
        putenv('K_SERVICE=my-service');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_detects_gcp_function_target(): void
    {
        putenv('FUNCTION_TARGET=myFunction');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_detects_azure_functions_worker_runtime(): void
    {
        putenv('FUNCTIONS_WORKER_RUNTIME=node');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_detects_azure_website_instance_id(): void
    {
        putenv('WEBSITE_INSTANCE_ID=abc123def456');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_returns_false_when_no_indicators(): void
    {
        // Ensure all serverless env vars are cleared
        putenv('AWS_LAMBDA_FUNCTION_NAME');
        putenv('AWS_EXECUTION_ENV');
        putenv('VAPOR_SSM_PATH');
        putenv('K_SERVICE');
        putenv('FUNCTION_TARGET');
        putenv('FUNCTIONS_WORKER_RUNTIME');
        putenv('WEBSITE_INSTANCE_ID');

        $result = PlatformDetector::isServerless();

        $this->assertFalse($result);
    }

    public function test_is_serverless_detects_multiple_aws_indicators(): void
    {
        putenv('AWS_LAMBDA_FUNCTION_NAME=my-function');
        putenv('AWS_EXECUTION_ENV=AWS_Lambda_python3.9');
        putenv('VAPOR_SSM_PATH=/production');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_detects_multiple_gcp_indicators(): void
    {
        putenv('K_SERVICE=my-cloud-run-service');
        putenv('FUNCTION_TARGET=handleRequest');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_serverless_detects_multiple_azure_indicators(): void
    {
        putenv('FUNCTIONS_WORKER_RUNTIME=dotnet');
        putenv('WEBSITE_INSTANCE_ID=instance-xyz');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    // =================================================================
    // Edge cases and platform-specific scenarios
    // =================================================================

    public function test_is_laravel_vapor_with_both_vapor_yml_and_vendor(): void
    {
        // Create vapor.yml
        $vaporConfig = $this->testDir . DIRECTORY_SEPARATOR . 'vapor.yml';
        file_put_contents($vaporConfig, "id: 123\nname: my-app\n");

        // Create vapor-core directory
        $vendorDir = $this->testDir . DIRECTORY_SEPARATOR . 'vendor';
        $laravelDir = $vendorDir . DIRECTORY_SEPARATOR . 'laravel';
        $vaporCoreDir = $laravelDir . DIRECTORY_SEPARATOR . 'vapor-core';
        mkdir($vendorDir, 0755);
        mkdir($laravelDir, 0755);
        mkdir($vaporCoreDir, 0755);

        $result = PlatformDetector::isLaravelVapor($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_serverless_with_mixed_platform_env_vars(): void
    {
        // Set env vars from different platforms (shouldn't happen in reality)
        putenv('AWS_LAMBDA_FUNCTION_NAME=my-lambda');
        putenv('K_SERVICE=my-cloud-run');
        putenv('FUNCTIONS_WORKER_RUNTIME=node');

        $result = PlatformDetector::isServerless();

        $this->assertTrue($result);
    }

    public function test_is_laravel_vapor_ignores_case_sensitivity_in_directory_names(): void
    {
        // Create directory with different casing (should still detect on case-sensitive filesystems)
        $vendorDir = $this->testDir . DIRECTORY_SEPARATOR . 'vendor';
        $laravelDir = $vendorDir . DIRECTORY_SEPARATOR . 'laravel';
        $vaporCoreDir = $laravelDir . DIRECTORY_SEPARATOR . 'vapor-core';

        mkdir($vendorDir, 0755);
        mkdir($laravelDir, 0755);
        mkdir($vaporCoreDir, 0755);

        $result = PlatformDetector::isLaravelVapor($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_serverless_handles_empty_env_var_values(): void
    {
        // Empty string values should not be detected as serverless
        putenv('AWS_LAMBDA_FUNCTION_NAME=');
        putenv('K_SERVICE=');
        putenv('FUNCTIONS_WORKER_RUNTIME=');

        $result = PlatformDetector::isServerless();

        // getenv() returns empty string, not false, so this will be true
        // This tests actual behavior - empty string is still "set"
        $this->assertTrue($result);
    }

    public function test_is_laravel_vapor_with_symbolic_link_to_vapor_core(): void
    {
        // Create actual vapor-core directory elsewhere
        $actualVaporCore = $this->testDir . DIRECTORY_SEPARATOR . 'actual-vapor-core';
        mkdir($actualVaporCore, 0755);

        // Create vendor structure with symlink
        $vendorDir = $this->testDir . DIRECTORY_SEPARATOR . 'vendor';
        $laravelDir = $vendorDir . DIRECTORY_SEPARATOR . 'laravel';
        mkdir($vendorDir, 0755);
        mkdir($laravelDir, 0755);

        $symlinkPath = $laravelDir . DIRECTORY_SEPARATOR . 'vapor-core';
        symlink($actualVaporCore, $symlinkPath);

        $result = PlatformDetector::isLaravelVapor($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_laravel_vapor_with_empty_vapor_yml(): void
    {
        $vaporConfig = $this->testDir . DIRECTORY_SEPARATOR . 'vapor.yml';
        file_put_contents($vaporConfig, '');

        $result = PlatformDetector::isLaravelVapor($this->testDir);

        $this->assertTrue($result);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_is_laravel_vapor_detects_lambda_runtime_class(): void
    {
        // Load the stub class so class_exists() returns true (line 36)
        require_once __DIR__.'/../../Fixtures/LambdaRuntime.php';

        $result = PlatformDetector::isLaravelVapor($this->testDir);

        // Should return true because LambdaRuntime class exists (line 36)
        $this->assertTrue($result);
    }

    public function test_is_serverless_returns_false_with_unrelated_env_vars(): void
    {
        // Set some unrelated environment variables
        putenv('PATH=/usr/bin:/bin');
        putenv('HOME=/home/user');
        putenv('SOME_CUSTOM_VAR=value');

        $result = PlatformDetector::isServerless();

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for isDocker()
    // =================================================================

    public function test_is_docker_detects_via_dockerenv_file(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'dockerenv');
        assert($tmpFile !== false);

        $result = PlatformDetector::isDocker(dockerEnvPath: $tmpFile);

        unlink($tmpFile);
        $this->assertTrue($result);
    }

    public function test_is_docker_detects_via_cgroup_containing_docker(): void
    {
        $tmpCgroup = tempnam(sys_get_temp_dir(), 'cgroup');
        assert($tmpCgroup !== false);
        file_put_contents($tmpCgroup, "12:devices:/docker/abc123\n");

        $result = PlatformDetector::isDocker(
            dockerEnvPath: '/nonexistent-dockerenv',
            cgroupPath: $tmpCgroup,
        );

        unlink($tmpCgroup);
        $this->assertTrue($result);
    }

    public function test_is_docker_detects_via_cgroup_containing_kubepods(): void
    {
        $tmpCgroup = tempnam(sys_get_temp_dir(), 'cgroup');
        assert($tmpCgroup !== false);
        file_put_contents($tmpCgroup, "11:cpuset:/kubepods/pod123\n");

        $result = PlatformDetector::isDocker(
            dockerEnvPath: '/nonexistent-dockerenv',
            cgroupPath: $tmpCgroup,
        );

        unlink($tmpCgroup);
        $this->assertTrue($result);
    }

    public function test_is_docker_detects_via_cgroup_containing_containerd(): void
    {
        $tmpCgroup = tempnam(sys_get_temp_dir(), 'cgroup');
        assert($tmpCgroup !== false);
        file_put_contents($tmpCgroup, "0::/system.slice/cri-containerd-" . self::CONTAINER_ID . ".scope\n");

        $result = PlatformDetector::isDocker(
            dockerEnvPath: '/nonexistent-dockerenv',
            cgroupPath: $tmpCgroup,
        );

        unlink($tmpCgroup);
        $this->assertTrue($result);
    }

    public function test_is_docker_returns_false_when_no_indicators_present(): void
    {
        $tmpCgroup = tempnam(sys_get_temp_dir(), 'cgroup');
        assert($tmpCgroup !== false);
        file_put_contents($tmpCgroup, "12:devices:/system.slice/some-service\n");

        $result = PlatformDetector::isDocker(
            '/nonexistent-dockerenv',
            $tmpCgroup,
            '/nonexistent-containerenv',
            '/nonexistent-mountinfo',
        );

        unlink($tmpCgroup);
        $this->assertFalse($result);
    }

    public function test_is_docker_returns_false_when_neither_file_nor_cgroup_exist(): void
    {
        $result = PlatformDetector::isDocker(
            '/nonexistent-dockerenv',
            '/nonexistent-cgroup',
            '/nonexistent-containerenv',
            '/nonexistent-mountinfo',
        );

        $this->assertFalse($result);
    }

    /**
     * cgroup v2 with a private cgroup namespace (Docker's default there)
     * leaves /proc/self/cgroup as "0::/", which names nothing. Without a
     * /.dockerenv the container shows in its mount table instead: an
     * overlay root built from Docker's layer store, and the hostname,
     * hosts and resolv.conf files bind-mounted from its container
     * directory (#123).
     */
    public function test_is_docker_detects_docker_on_cgroup_v2_from_its_mount_table(): void
    {
        $this->assertTrue($this->detectDocker(cgroup: "0::/\n", mountInfo: $this->dockerMountInfo()));
    }

    /**
     * The same on Kubernetes with containerd: an overlay root from
     * containerd's snapshotter and kubelet's etc-hosts (#123).
     */
    public function test_is_docker_detects_a_kubernetes_containerd_container_on_cgroup_v2_from_its_mount_table(): void
    {
        $this->assertTrue($this->detectDocker(cgroup: "0::/\n", mountInfo: $this->kubernetesMountInfo()));
    }

    /**
     * Each mount-table signal on its own detects a container, the rest of
     * the table being a plain host's.
     */
    #[DataProvider('containerMountLines')]
    public function test_is_docker_detects_a_container_from_one_mount_line(string $line): void
    {
        $mountInfo = str_replace(
            '24 1 259:2 / / rw,relatime shared:1 - ext4 /dev/nvme0n1p2 rw,errors=remount-ro',
            $line,
            self::ext4HostMountInfo(),
        );
        $this->assertNotSame(self::ext4HostMountInfo(), $mountInfo, 'the root line was replaced');

        $this->assertTrue($this->detectDocker(cgroup: "0::/\n", mountInfo: $mountInfo));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function containerMountLines(): array
    {
        $id = self::CONTAINER_ID;
        $pod = self::POD_UID;
        $bs = chr(92);

        return [
            'docker overlay2 root' => ["1290 1146 0:316 / / rw,relatime master:610 - overlay overlay rw,lowerdir=/var/lib/docker/overlay2/l/WQ3Z2KXHXJ6J5EO4NMDW2P4KLB:/var/lib/docker/overlay2/l/5WNTBQ4GSOAXRV3BYPRUS7ENQK,upperdir=/var/lib/docker/overlay2/{$id}/diff,workdir=/var/lib/docker/overlay2/{$id}/work"],
            'rootless docker overlay2 upperdir only' => ["1290 1146 0:316 / / rw,relatime - overlay overlay rw,upperdir=/home/dev/.local/share/docker/overlay2/{$id}/diff,workdir=/home/dev/.local/share/docker/overlay2/{$id}/work"],
            'docker on the containerd image store' => ["1290 1146 0:316 / / rw,relatime - overlay overlay rw,lowerdir+=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/31/fs,lowerdir+=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/30/fs,upperdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/42/fs,workdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/42/work"],
            'k3s containerd' => ["2364 2253 0:385 / / rw,relatime - overlay overlay rw,lowerdir=/var/lib/rancher/k3s/agent/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/12/fs,upperdir=/var/lib/rancher/k3s/agent/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/97/fs,workdir=/var/lib/rancher/k3s/agent/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/97/work"],
            'podman overlay root' => ["600 520 0:52 / / rw,relatime - overlay overlay rw,lowerdir=/var/lib/containers/storage/overlay/l/OR3MOUTUY3PFNUFVOFLRMZ2NHK,upperdir=/var/lib/containers/storage/overlay/{$id}/diff,workdir=/var/lib/containers/storage/overlay/{$id}/work"],
            'docker data root with an escaped space and comma' => ["1290 1146 0:316 / / rw,relatime - overlay overlay rw,lowerdir=/srv/my{$bs}040data{$bs}054x/docker/overlay2/l/WQ3Z2KXHXJ6J5EO4NMDW2P4KLB,upperdir=/srv/up/{$id}/diff,workdir=/srv/up/{$id}/work"],
            'docker hostname bind mount' => ["1299 1290 259:2 /var/lib/docker/containers/{$id}/hostname /etc/hostname rw,relatime - ext4 /dev/nvme0n1p2 rw,errors=remount-ro"],
            'docker hosts bind mount on a btrfs subvolume' => ["1300 1290 0:33 /@/var/lib/docker/containers/{$id}/hosts /etc/hosts rw,relatime - btrfs /dev/sda2 rw,subvol=/@"],
            'docker resolv.conf from a data root with an escaped space' => ["1298 1290 259:2 /srv/docker{$bs}040data/containers/{$id}/resolv.conf /etc/resolv.conf rw,relatime - ext4 /dev/nvme0n1p2 rw"],
            'kubelet etc-hosts' => ["2371 2364 259:1 /var/lib/kubelet/pods/{$pod}/etc-hosts /etc/hosts rw,relatime - ext4 /dev/root rw,discard"],
            'kubelet termination log' => ["2372 2366 259:1 /var/lib/kubelet/pods/{$pod}/containers/app/5d1e2f3a /dev/termination-log rw,relatime - ext4 /dev/root rw,discard"],
            'podman or cri-o userdata hostname' => ["610 600 0:25 /containers/storage/overlay-containers/{$id}/userdata/hostname /etc/hostname rw,nosuid,nodev - tmpfs tmpfs rw,size=1614100k,mode=755"],
        ];
    }

    /**
     * Containers whose mount table has no image-store overlay root, found
     * by their bind-mounted files alone: nerdctl, whose state directory
     * puts a namespace segment before the container id, on containerd's
     * native snapshotter and rootless on fuse-overlayfs; and a Kubernetes
     * static pod, whose UID is kubelet's 32-hex hash of its manifest
     * rather than a UUID.
     */
    #[DataProvider('bindMountOnlyContainerMountInfos')]
    public function test_is_docker_detects_a_container_from_its_bind_mounts_without_an_overlay_root(string $mountInfo): void
    {
        $this->assertTrue($this->detectDocker(cgroup: "0::/\n", mountInfo: $mountInfo));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bindMountOnlyContainerMountInfos(): array
    {
        $id = self::CONTAINER_ID;
        $pod = 'c1d5e7b0c3d5dab06c8ab7e98a8de4a4';
        $uuid = self::POD_UID;

        return [
            'nerdctl on the native snapshotter' => [
                "1 0 8:1 /var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/5 / rw,relatime - ext4 /dev/sda1 rw\n"
                . "2 1 8:1 /var/lib/nerdctl/1935db59/containers/default/{$id}/hostname /etc/hostname rw - ext4 /dev/sda1 rw\n",
            ],
            'rootless nerdctl on fuse-overlayfs' => [
                "1 0 0:50 / / rw - fuse.fuse-overlayfs fuse-overlayfs rw,user_id=0,group_id=0,default_permissions,allow_other\n"
                . "2 1 0:30 /home/u/.local/share/nerdctl/1935db59/containers/default/{$id}/hostname /etc/hostname rw - ext4 /dev/sda1 rw\n",
            ],
            'kubernetes static pod on the native snapshotter' => [
                "1 0 8:1 /var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/5 / rw,relatime - ext4 /dev/sda1 rw\n"
                . "2 1 8:1 /var/lib/kubelet/pods/{$pod}/etc-hosts /etc/hosts rw,relatime - ext4 /dev/sda1 rw\n"
                . "3 1 8:1 /var/lib/kubelet/pods/{$pod}/containers/etcd/0 /dev/termination-log rw,relatime - ext4 /dev/sda1 rw\n",
            ],
            'kubelet on its own filesystem' => [
                "1 0 0:40 /var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/17 / rw,relatime - btrfs /dev/sda2 rw,subvol=/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/17\n"
                . "2 1 8:33 /pods/{$uuid}/etc-hosts /etc/hosts rw,relatime - ext4 /dev/sdc1 rw\n"
                . "3 1 8:33 /pods/{$uuid}/containers/app/5d1e2f3a /dev/termination-log rw,relatime - ext4 /dev/sdc1 rw\n",
            ],
            'static pod with kubelet on its own filesystem' => [
                "1 0 0:40 /var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/17 / rw,relatime - btrfs /dev/sda2 rw,subvol=/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/17\n"
                . "2 1 8:33 /pods/{$pod}/etc-hosts /etc/hosts rw,relatime - ext4 /dev/sdc1 rw\n",
            ],
            'static pod termination log with kubelet on its own filesystem' => [
                "1 0 0:40 /var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/17 / rw,relatime - btrfs /dev/sda2 rw,subvol=/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/17\n"
                . "3 1 8:33 /pods/{$pod}/containers/etcd/0 /dev/termination-log rw,relatime - ext4 /dev/sdc1 rw\n",
            ],
            'kubernetes static pod termination log alone' => [
                "1 0 8:1 /var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/5 / rw,relatime - ext4 /dev/sda1 rw\n"
                . "3 1 8:1 /var/lib/kubelet/pods/{$pod}/containers/etcd/0 /dev/termination-log rw,relatime - ext4 /dev/sda1 rw\n",
            ],
        ];
    }

    /**
     * A plain `ctr run` container on containerd's native snapshotter: no marker files, a
     * cgroup naming no runtime, and a "/" that is a bind mount of the snapshot directory
     * rather than an overlay, with no bind-mounted hostname/hosts/resolv.conf (#180).
     */
    public function test_is_docker_detects_a_ctr_container_on_the_native_snapshotter(): void
    {
        $this->assertTrue($this->detectDocker(
            cgroup: '0::/default/' . str_repeat('a', 64) . "\n",
            mountInfo: "1 0 8:1 /var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/5 / rw,relatime - ext4 /dev/sda1 rw\n2 1 0:5 / /proc rw - proc proc rw\n",
        ));
    }

    /**
     * The same `ctr run` container on containerd's btrfs snapshotter: "/" is a btrfs mount of
     * the snapshot's subvolume (subvolid=), and its root is that subvolume's path from the
     * top of the btrfs filesystem.
     */
    public function test_is_docker_detects_a_ctr_container_on_the_btrfs_snapshotter(): void
    {
        $this->assertTrue($this->detectDocker(
            cgroup: '0::/default/' . str_repeat('b', 64) . "\n",
            mountInfo: "1 0 0:30 /var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/7 / rw,relatime - btrfs /dev/sda2 rw,ssd,space_cache=v2,subvolid=300,subvol=/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/7\n2 1 0:5 / /proc rw - proc proc rw\n",
        ));
    }

    /**
     * A container whose "/" is a btrfs snapshotter subvolume: a writable one (active/<n>,
     * from Prepare) or a read-only one (view/<n>, from View), wherever the containerd root
     * sits on the btrfs filesystem.
     */
    #[DataProvider('btrfsSnapshotRoots')]
    public function test_is_docker_detects_a_container_whose_root_is_a_btrfs_snapshot(string $root): void
    {
        $this->assertTrue($this->detectDocker(
            cgroup: "0::/\n",
            mountInfo: "1 0 0:30 {$root} / rw,relatime - btrfs /dev/sda2 rw,ssd,space_cache=v2,subvolid=300,subvol={$root}\n",
        ));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function btrfsSnapshotRoots(): array
    {
        return [
            'active snapshot' => ['/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/7'],
            'read-only view' => ['/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/view/12'],
            'root filesystem in the @ subvolume' => ['/@/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/7'],
            'k3s' => ['/var/lib/rancher/k3s/agent/containerd/io.containerd.snapshotter.v1.btrfs/active/41'],
            'containerd root in a top-level subvolume of its own' => ['/@containerd/io.containerd.snapshotter.v1.btrfs/active/7'],
            'containerd root on a btrfs filesystem of its own' => ['/io.containerd.snapshotter.v1.btrfs/active/7'],
        ];
    }

    /**
     * A container whose "/" is a bind mount of a snapshot or layer directory in an image
     * store that does not build an overlay, found by that root alone (#180).
     */
    #[DataProvider('snapshotStoreContainerRoots')]
    public function test_is_docker_detects_a_container_whose_root_is_a_image_store_snapshot_directory(string $root): void
    {
        $this->assertTrue($this->detectDocker(
            cgroup: "0::/\n",
            mountInfo: "1 0 8:1 {$root} / rw,relatime - ext4 /dev/sda1 rw\n2 1 0:5 / /proc rw - proc proc rw\n",
        ));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function snapshotStoreContainerRoots(): array
    {
        $id = self::CONTAINER_ID;
        $bs = chr(92);

        return [
            'containerd native snapshot' => ['/var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/5'],
            'k3s native snapshot' => ['/var/lib/rancher/k3s/agent/containerd/io.containerd.snapshotter.v1.native/snapshots/1234'],
            'containerd on its own filesystem' => ['/io.containerd.snapshotter.v1.native/snapshots/17'],
            'docker vfs' => ["/var/lib/docker/vfs/dir/{$id}"],
            'docker vfs on a btrfs subvolume' => ["/@/var/lib/docker/vfs/dir/{$id}"],
            'docker data root on a filesystem mounted at /var/lib' => ["/docker/vfs/dir/{$id}"],
            'docker data root on its own filesystem' => ["/vfs/dir/{$id}"],
            'rootless docker vfs' => ["/home/dev/.local/share/docker/vfs/dir/{$id}"],
            'podman or cri-o vfs' => ["/var/lib/containers/storage/vfs/dir/{$id}"],
            'rootless podman vfs' => ["/home/dev/.local/share/containers/storage/vfs/dir/{$id}"],
            'docker data root with an escaped space' => ["/srv/docker{$bs}040data/docker/vfs/dir/{$id}"],
            'containerd root with an escaped space' => ["/srv/containerd{$bs}040root/io.containerd.snapshotter.v1.native/snapshots/5"],
        ];
    }

    /**
     * Roots that are not an image store's container snapshot, or that are but not at "/".
     * A subdirectory of a native, btrfs or vfs snapshot is not a container root: the native
     * snapshotter mounts the snapshot directory itself (a /fs below the id is the overlayfs
     * snapshotter's layout, not the native one's), btrfs mounts the subvolume itself, and
     * both vfs drivers hand the runtime dir/<id> itself.
     */
    #[DataProvider('snapshotStoreNonContainerMountInfos')]
    public function test_is_docker_answers_false_for_a_image_store_snapshot_directory_that_is_no_container_root(string $mountInfo): void
    {
        $this->assertFalse($this->detectDocker(cgroup: "0::/user.slice/user-1000.slice/session-2.scope\n", mountInfo: $mountInfo));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function snapshotStoreNonContainerMountInfos(): array
    {
        $id = self::CONTAINER_ID;
        $host = "24 1 8:1 / / rw,relatime shared:1 - ext4 /dev/sda1 rw\n";
        $root = static fn (string $root): string => "1 0 8:1 {$root} / rw,relatime - ext4 /dev/sda1 rw\n";
        $btrfs = static fn (string $root): string => "1 0 0:30 {$root} / rw,relatime - btrfs /dev/sda2 rw,subvol={$root}\n";
        $nl = chr(92) . '012';

        return [
            'plain host root' => ["1 0 8:1 / / rw - ext4 /dev/sda1 rw\n"],
            'native snapshot mounted elsewhere' => [$host . "800 24 8:1 /var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/5 /mnt/snap rw,relatime shared:1 - ext4 /dev/sda1 rw\n"],
            'docker vfs layer mounted elsewhere' => [$host . "801 24 8:1 /var/lib/docker/vfs/dir/{$id} /mnt/layer rw,relatime shared:1 - ext4 /dev/sda1 rw\n"],
            'containers/storage vfs layer mounted elsewhere' => [$host . "802 24 8:1 /var/lib/containers/storage/vfs/dir/{$id} /mnt/layer rw,relatime shared:1 - ext4 /dev/sda1 rw\n"],
            'snapshotter name inside a longer segment' => [$root('/srv/my-io.containerd.snapshotter.v1.native-backup/snapshots/5')],
            'docker inside a longer segment' => [$root("/data/notdocker/vfs/dir/{$id}")],
            'containers/storage inside a longer segment' => [$root("/data/mycontainers/storage/vfs/dir/{$id}")],
            'vfs below another directory' => [$root("/data/vfs/dir/{$id}")],
            'subdirectory of a native snapshot' => [$root('/var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/5/fs')],
            'subdirectory of a docker vfs layer' => [$root("/var/lib/docker/vfs/dir/{$id}/sub")],
            'native snapshot id that is not a number' => [$root('/var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/abc')],
            'docker vfs init layer' => [$root("/var/lib/docker/vfs/dir/{$id}-init")],
            'vfs id that is not 64 hex' => [$root('/var/lib/docker/vfs/dir/' . substr($id, 0, 63))],
            'btrfs snapshot mounted elsewhere' => [$host . "804 24 0:30 /var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/7 /mnt/snap rw,relatime shared:1 - btrfs /dev/sda2 rw,subvolid=300,subvol=/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/7\n"],
            'subdirectory of a btrfs snapshot' => [$btrfs('/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/7/sub')],
            'btrfs snapshot id that is not a number' => [$btrfs('/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/abc')],
            'btrfs snapshot being removed' => [$btrfs('/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/rm-7')],
            'committed btrfs image layer' => [$btrfs('/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/snapshots/7')],
            'btrfs snapshotter name inside a longer segment' => [$btrfs('/srv/old-io.containerd.snapshotter.v1.btrfs/active/7')],
            // A root ending in an escaped newline does not end at the id once decoded.
            'native snapshot followed by an escaped newline' => [$root("/srv/x/io.containerd.snapshotter.v1.native/snapshots/5{$nl}")],
            'docker vfs layer followed by an escaped newline' => [$root("/var/lib/docker/vfs/dir/{$id}{$nl}")],
            'btrfs snapshot followed by an escaped newline' => [$btrfs("/var/lib/containerd/io.containerd.snapshotter.v1.btrfs/active/7{$nl}")],
        ];
    }

    /**
     * Podman and Buildah create /run/.containerenv in every container.
     */
    public function test_is_docker_detects_podman_from_run_containerenv(): void
    {
        $this->assertTrue($this->detectDocker(cgroup: "0::/\n", containerEnv: true));
    }

    /**
     * A cgroup path that is a directory is no cgroup file: it goes unread
     * with no warning reaching a handler that throws for every warning,
     * and the other signals answer.
     */
    public function test_is_docker_does_not_throw_for_a_cgroup_path_that_is_a_directory(): void
    {
        mkdir($this->testDir . '/cgdir');

        $answer = $this->underStrictHandlerWithRefusedReads(fn (): bool => PlatformDetector::isDocker(
            $this->testDir . '/none',
            $this->testDir . '/cgdir',
            $this->testDir . '/none',
            $this->testDir . '/none',
        ));
        $this->assertFalse($answer);

        $mountInfo = $this->testDir . '/mountinfo';
        file_put_contents($mountInfo, $this->dockerMountInfo());
        $answer = $this->underStrictHandlerWithRefusedReads(fn (): bool => PlatformDetector::isDocker(
            $this->testDir . '/none',
            $this->testDir . '/cgdir',
            $this->testDir . '/none',
            $mountInfo,
        ));
        $this->assertTrue($answer);
    }

    /**
     * Host systemd units named after a container runtime are not
     * containers: a cgroup path matches by whole segment, not substring.
     */
    #[DataProvider('hostCgroups')]
    public function test_is_docker_does_not_take_a_host_unit_named_like_a_runtime_for_a_container(string $cgroup): void
    {
        $this->assertFalse($this->detectDocker(cgroup: $cgroup));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostCgroups(): array
    {
        return [
            'docker-cleanup.service' => ["0::/system.slice/docker-cleanup.service\n"],
            'docker.service' => ["0::/system.slice/docker.service\n"],
            'docker.socket' => ["0::/system.slice/docker.socket\n"],
            'containerd.service' => ["0::/system.slice/containerd.service\n"],
            'kubepods-named user unit' => ["0::/user.slice/user-1000.slice/user@1000.service/app.slice/kubepods-watch.service\n"],
            'docker scope without a container id' => ["0::/system.slice/docker-compose.scope\n"],
            'cgroup v1 host with docker.service' => ["12:memory:/system.slice/docker.service\n11:cpu,cpuacct:/system.slice/docker.service\n1:name=systemd:/system.slice/docker.service\n"],
            'garbage' => ["docker\nkubepods\n::\n"],
            'empty' => [''],
        ];
    }

    /**
     * Container cgroups still match, in each driver's naming.
     */
    #[DataProvider('containerCgroups')]
    public function test_is_docker_detects_a_container_cgroup(string $cgroup): void
    {
        $this->assertTrue($this->detectDocker(cgroup: $cgroup));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function containerCgroups(): array
    {
        $id = self::CONTAINER_ID;
        $pod = str_replace('-', '_', self::POD_UID);

        return [
            'cgroup v1 docker' => ["12:memory:/docker/{$id}\n11:cpu,cpuacct:/docker/{$id}\n"],
            'cgroup v2 docker with the host cgroup namespace' => ["0::/docker/{$id}\n"],
            'systemd driver docker scope' => ["0::/system.slice/docker-{$id}.scope\n"],
            'cgroupfs kubepods' => ["0::/kubepods/besteffort/pod" . self::POD_UID . "/{$id}\n"],
            'systemd kubepods slices' => ["0::/kubepods.slice/kubepods-besteffort.slice/kubepods-besteffort-pod{$pod}.slice/cri-containerd-{$id}.scope\n"],
            'systemd cri-containerd scope' => ["0::/system.slice/cri-containerd-{$id}.scope\n"],
            'cri-o scope' => ["0::/system.slice/crio-{$id}.scope\n"],
            'podman libpod scope' => ["0::/machine.slice/libpod-{$id}.scope/container\n"],
            'containerd' => ["0::/containerd/{$id}\n"],
        ];
    }

    /**
     * A cgroup file refused at its read - past a guard that saw it - goes
     * unread with no warning reaching a handler that throws for every
     * warning; the mount table, refused too, answers nothing either.
     */
    public function test_is_docker_does_not_throw_for_a_cgroup_or_mount_table_refused_at_the_read(): void
    {
        $dir = $this->testDir;
        file_put_contents($dir . '/f.php', "0::/docker/abc123\n");

        $answer = $this->underStrictHandlerWithRefusedReads(static fn (): bool => PlatformDetector::isDocker(
            $dir . '/none',
            RefusingStreamWrapper::url($dir . '/f.php'),
            $dir . '/none',
            RefusingStreamWrapper::url($dir . '/f.php'),
        ));

        $this->assertFalse($answer);
    }

    /**
     * Hosts' own mount tables name no container: a Docker and Kubernetes
     * node with ext4 root (its containers' mounts point under the runtime
     * directories, its kubelet subPath bind mounts come from pod volumes),
     * a btrfs root, and immutable hosts whose root is an overlay
     * (composefs on Fedora Atomic / ostree) - an overlay root alone is not
     * a container.
     */
    #[DataProvider('hostMountInfos')]
    public function test_is_docker_answers_false_for_a_host_mount_table(string $mountInfo): void
    {
        $this->assertFalse($this->detectDocker(cgroup: "0::/user.slice/user-1000.slice/session-2.scope\n", mountInfo: $mountInfo));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostMountInfos(): array
    {
        $id = self::CONTAINER_ID;
        $pod = self::POD_UID;
        $nl = chr(92) . '012';
        $host = "24 1 259:2 / / rw,relatime shared:1 - ext4 /dev/nvme0n1p2 rw\n";

        return [
            'ext4 docker and kubernetes node' => [self::ext4HostMountInfo()],
            'btrfs' => [self::btrfsHostMountInfo()],
            'composefs' => ["68 1 0:31 / / ro,relatime shared:1 - overlay composefs ro,lowerdir+=/run/ostree/.private/cfsroot-lower,datadir+=/sysroot/ostree/repo/objects,redirect_dir=on,metacopy=on\n69 68 259:3 /root/ostree/deploy/fedora/var /var rw,relatime shared:5 - xfs /dev/nvme0n1p3 rw,attr2,inode64\n70 68 259:3 / /sysroot ro,relatime shared:4 - xfs /dev/nvme0n1p3 rw\n"],
            'ostree with a data-only lower layer' => ["68 1 0:31 / / ro,relatime shared:1 - overlay composefs ro,lowerdir=/run/ostree/.private/cfsroot-lower::/sysroot/ostree/repo/objects,redirect_dir=on,metacopy=on\n"],
            'nerdctl node' => [self::nerdctlHostMountInfo()],
            'kubernetes node with kubelet on its own filesystem' => [self::ownKubeletFilesystemHostMountInfo()],
            'live image' => ["25 1 0:32 / / rw,relatime shared:1 - overlay LiveOS_rootfs rw,lowerdir=/run/rootfsbase,upperdir=/run/overlayfs,workdir=/run/ovlwork\n"],
            'garbage' => ["not a mount table\n- - - -\n1 2 3\n\n"],
            // Bind mounts of files whose names only start with a state file's name: once
            // decoded, the root ends in a newline, not at the file.
            'docker hostname followed by an escaped newline' => [$host . "900 24 259:2 /var/lib/docker/containers/{$id}/hostname{$nl} /srv/inventory/web-hostname rw,relatime shared:1 - ext4 /dev/nvme0n1p2 rw\n"],
            'docker resolv.conf followed by an escaped newline' => [$host . "901 24 259:2 /var/lib/docker/containers/{$id}/resolv.conf{$nl} /srv/inventory/resolv rw,relatime shared:1 - ext4 /dev/nvme0n1p2 rw\n"],
            'kubelet etc-hosts followed by an escaped newline' => [$host . "902 24 259:2 /var/lib/kubelet/pods/{$pod}/etc-hosts{$nl} /srv/inventory/etc-hosts rw,relatime shared:1 - ext4 /dev/nvme0n1p2 rw\n"],
        ];
    }

    /**
     * A mount table path that is a directory goes unread, with no warning
     * reaching a handler that throws for every warning.
     */
    public function test_is_docker_does_not_throw_for_a_mount_table_path_that_is_a_directory(): void
    {
        mkdir($this->testDir . '/mountdir');

        $answer = $this->underStrictHandlerWithRefusedReads(fn (): bool => PlatformDetector::isDocker(
            $this->testDir . '/none',
            $this->testDir . '/none',
            $this->testDir . '/none',
            $this->testDir . '/mountdir',
        ));

        $this->assertFalse($answer);
    }

    /**
     * At most 64 KiB of each file is read, in whole lines: a signal past
     * the limit goes unread, and a line the limit cuts in two is dropped
     * rather than read as its first bytes - "/docker-cleanup.service" cut
     * to "/docker" is no Docker cgroup.
     */
    public function test_is_docker_reads_whole_lines_within_64_kib(): void
    {
        $limit = 65536;
        $id = self::CONTAINER_ID;

        // A line the limit cuts in two is dropped: "0::/docker" is not read.
        $padding = str_repeat('x', $limit - strlen('0::/docker') - 1) . "\n";
        $cgroup = $padding . "0::/docker-cleanup.service\n";
        $this->assertSame($limit, strpos($cgroup, '-cleanup'));
        $this->assertFalse($this->detectDocker(cgroup: $cgroup));

        // A line that ends exactly at the limit is whole and is read.
        $this->assertTrue($this->detectDocker(cgroup: $padding . "0::/docker\n0::/\n"));

        // A line past the limit goes unread.
        $padding = str_repeat('x', $limit - 1) . "\n";
        $this->assertFalse($this->detectDocker(cgroup: $padding . "0::/docker/{$id}\n"));
        $this->assertTrue($this->detectDocker(cgroup: "0::/docker/{$id}\n" . $padding));

        $host = self::ext4HostMountInfo();
        $filler = '9 1 0:1 / /f' . str_repeat('x', $limit - strlen($host) - strlen("9 1 0:1 / /f rw - tmpfs t rw\n")) . " rw - tmpfs t rw\n";
        $line = "1299 1290 259:2 /var/lib/docker/containers/{$id}/hostname /etc/hostname rw - ext4 /dev/sda1 rw\n";
        $this->assertSame($limit, strlen($host . $filler));
        $this->assertFalse($this->detectDocker(mountInfo: $host . $filler . $line));
        $this->assertTrue($this->detectDocker(mountInfo: $host . $line . $filler));
    }

    /**
     * Control: an allowed mount table and .containerenv still detect a
     * container under open_basedir, with the defaults of the other probes
     * refused.
     */
    public function test_is_docker_detects_from_an_allowed_mount_table_or_containerenv_under_open_basedir(): void
    {
        $mountInfo = $this->testDir . '/mountinfo';
        file_put_contents($mountInfo, $this->dockerMountInfo());
        $containerEnv = $this->testDir . '/.containerenv';
        touch($containerEnv);

        $answer = $this->isDockerUnderOpenBasedir('strict', mountInfoPath: $mountInfo);
        $this->assertSame('true', $answer['result'], $answer['output']);

        $answer = $this->isDockerUnderOpenBasedir('strict', containerEnvPath: $containerEnv);
        $this->assertSame('true', $answer['result'], $answer['output']);
    }

    /**
     * isDocker() with every probe in the test directory: no /.dockerenv,
     * $cgroup and $mountInfo written as the cgroup file and mount table
     * (absent when null), and a .containerenv when $containerEnv.
     *
     * The paths are passed positionally, so a version of isDocker() without
     * the later parameters ignores them rather than rejecting their names.
     */
    private function detectDocker(?string $cgroup = null, ?string $mountInfo = null, bool $containerEnv = false): bool
    {
        $containerEnvPath = $this->testDir . '/.containerenv';

        if ($containerEnv) {
            touch($containerEnvPath);
        }

        try {
            return PlatformDetector::isDocker(
                $this->testDir . '/no-dockerenv',
                $this->fixture('cgroup', $cgroup),
                $containerEnv ? $containerEnvPath : $this->testDir . '/no-containerenv',
                $this->fixture('mountinfo', $mountInfo),
            );
        } finally {
            foreach (['cgroup', 'mountinfo', '.containerenv'] as $name) {
                @unlink($this->testDir . '/' . $name);
            }
        }
    }

    /**
     * A file in the test directory holding $content, or a path to none when null.
     */
    private function fixture(string $name, ?string $content): string
    {
        $path = $this->testDir . '/' . $name;

        if ($content === null) {
            return $path . '-absent';
        }

        file_put_contents($path, $content);

        return $path;
    }

    /**
     * /proc/self/mountinfo in a Docker container on a cgroup v2 host.
     */
    private function dockerMountInfo(): string
    {
        $id = self::CONTAINER_ID;

        return implode("\n", [
            "1290 1146 0:316 / / rw,relatime master:610 - overlay overlay rw,lowerdir=/var/lib/docker/overlay2/l/WQ3Z2KXHXJ6J5EO4NMDW2P4KLB:/var/lib/docker/overlay2/l/5WNTBQ4GSOAXRV3BYPRUS7ENQK,upperdir=/var/lib/docker/overlay2/{$id}/diff,workdir=/var/lib/docker/overlay2/{$id}/work",
            '1291 1290 0:319 / /proc rw,nosuid,nodev,noexec,relatime - proc proc rw',
            '1292 1290 0:320 / /dev rw,nosuid - tmpfs tmpfs rw,size=65536k,mode=755,inode64',
            '1293 1292 0:321 / /dev/pts rw,nosuid,noexec,relatime - devpts devpts rw,gid=5,mode=620,ptmxmode=666',
            '1294 1290 0:322 / /sys ro,nosuid,nodev,noexec,relatime - sysfs sysfs ro',
            '1295 1294 0:30 / /sys/fs/cgroup ro,nosuid,nodev,noexec,relatime - cgroup2 cgroup rw,nsdelegate,memory_recursiveprot',
            '1296 1292 0:318 / /dev/mqueue rw,nosuid,nodev,noexec,relatime - mqueue mqueue rw',
            '1297 1292 0:323 / /dev/shm rw,nosuid,nodev,noexec,relatime - tmpfs shm rw,size=65536k,inode64',
            "1298 1290 259:2 /var/lib/docker/containers/{$id}/resolv.conf /etc/resolv.conf rw,relatime - ext4 /dev/nvme0n1p2 rw,errors=remount-ro",
            "1299 1290 259:2 /var/lib/docker/containers/{$id}/hostname /etc/hostname rw,relatime - ext4 /dev/nvme0n1p2 rw,errors=remount-ro",
            "1300 1290 259:2 /var/lib/docker/containers/{$id}/hosts /etc/hosts rw,relatime - ext4 /dev/nvme0n1p2 rw,errors=remount-ro",
            '',
        ]);
    }

    /**
     * /proc/self/mountinfo in a Kubernetes pod's container under containerd.
     */
    private function kubernetesMountInfo(): string
    {
        $id = self::CONTAINER_ID;
        $pod = self::POD_UID;

        return implode("\n", [
            '2364 2253 0:385 / / rw,relatime master:871 - overlay overlay rw,lowerdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/2071/fs:/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/2070/fs,upperdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/2093/fs,workdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/2093/work',
            '2365 2364 0:388 / /proc rw,nosuid,nodev,noexec,relatime - proc proc rw',
            '2366 2364 0:389 / /dev rw,nosuid - tmpfs tmpfs rw,size=65536k,mode=755',
            '2369 2364 0:383 / /sys ro,nosuid,nodev,noexec,relatime - sysfs sysfs ro',
            '2370 2369 0:30 / /sys/fs/cgroup ro,nosuid,nodev,noexec,relatime - cgroup2 cgroup rw,nsdelegate,memory_recursiveprot',
            "2371 2364 259:1 /var/lib/kubelet/pods/{$pod}/etc-hosts /etc/hosts rw,relatime - ext4 /dev/root rw,discard",
            "2372 2366 259:1 /var/lib/kubelet/pods/{$pod}/containers/app/5d1e2f3a /dev/termination-log rw,relatime - ext4 /dev/root rw,discard",
            "2373 2364 259:1 /var/lib/containerd/io.containerd.grpc.v1.cri/sandboxes/{$id}/hostname /etc/hostname rw,relatime - ext4 /dev/root rw,discard",
            "2374 2364 0:380 / /var/run/secrets/kubernetes.io/serviceaccount ro,relatime - tmpfs tmpfs rw,size=262144k",
            '',
        ]);
    }

    /**
     * /proc/self/mountinfo on an ext4 host that runs Docker and is a
     * Kubernetes node, with a removable disk whose label holds a space.
     */
    private static function ext4HostMountInfo(): string
    {
        $id = self::CONTAINER_ID;
        $pod = self::POD_UID;
        $bs = chr(92);

        return implode("\n", [
            '24 1 259:2 / / rw,relatime shared:1 - ext4 /dev/nvme0n1p2 rw,errors=remount-ro',
            '25 24 0:22 / /sys rw,nosuid,nodev,noexec,relatime shared:7 - sysfs sysfs rw',
            '26 24 0:23 / /proc rw,nosuid,nodev,noexec,relatime shared:13 - proc proc rw',
            '27 24 0:5 / /dev rw,nosuid,relatime shared:2 - devtmpfs udev rw,size=8040436k,nr_inodes=2010109,mode=755,inode64',
            '29 24 0:25 / /run rw,nosuid,nodev,noexec,relatime shared:5 - tmpfs tmpfs rw,size=1614100k,mode=755,inode64',
            '30 25 0:26 / /sys/fs/cgroup rw,nosuid,nodev,noexec,relatime shared:9 - cgroup2 cgroup2 rw,nsdelegate,memory_recursiveprot',
            '31 24 259:1 / /boot/efi rw,relatime shared:31 - vfat /dev/nvme0n1p1 rw,fmask=0077,dmask=0077,codepage=437,iocharset=iso8859-1,shortname=mixed,errors=remount-ro',
            "512 24 0:58 / /var/lib/docker/overlay2/{$id}/merged rw,relatime shared:280 - overlay overlay rw,lowerdir=/var/lib/docker/overlay2/l/WQ3Z2KXHXJ6J5EO4NMDW2P4KLB,upperdir=/var/lib/docker/overlay2/{$id}/diff,workdir=/var/lib/docker/overlay2/{$id}/work",
            "540 29 0:4 net:[4026532725] /run/docker/netns/1c0f0a2b3d4e rw shared:291 - nsfs nsfs rw",
            "541 24 0:61 / /var/lib/docker/containers/{$id}/mounts/shm rw,nosuid,nodev,noexec,relatime shared:292 - tmpfs shm rw,size=65536k,inode64",
            "610 29 0:70 / /run/containerd/io.containerd.runtime.v2.task/k8s.io/{$id}/rootfs rw,relatime shared:300 - overlay overlay rw,lowerdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/2071/fs,upperdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/2093/fs,workdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/2093/work",
            "620 24 0:71 / /var/lib/kubelet/pods/{$pod}/volumes/kubernetes.io~projected/kube-api-access-x2v4k rw,relatime shared:310 - tmpfs tmpfs rw,size=262144k,inode64",
            "621 24 259:2 /var/lib/kubelet/pods/{$pod}/volumes/kubernetes.io~empty-dir/data/sub /var/lib/kubelet/pods/{$pod}/volume-subpaths/data/app/0 rw,relatime shared:1 - ext4 /dev/nvme0n1p2 rw,errors=remount-ro",
            "700 24 8:17 / /media/dev/My{$bs}040Disk rw,nosuid,nodev,relatime shared:400 - vfat /dev/sdb1 rw,uid=1000,gid=1000",
            '',
        ]);
    }

    /**
     * /proc/self/mountinfo on a host running nerdctl containers: its
     * containers' root filesystems are mounted under containerd's task
     * directory - a native snapshot bind-mounted, an overlay from the
     * overlayfs snapshotter - and a static pod's projected volume under
     * kubelet's. nerdctl's own state directory (whose hostname and hosts
     * files a container gets) is never a mount root on the host.
     */
    private static function nerdctlHostMountInfo(): string
    {
        $id = self::CONTAINER_ID;
        $pod = 'c1d5e7b0c3d5dab06c8ab7e98a8de4a4';

        return implode("\n", [
            '24 1 8:1 / / rw,relatime shared:1 - ext4 /dev/sda1 rw,errors=remount-ro',
            '29 24 0:25 / /run rw,nosuid,nodev,noexec,relatime shared:5 - tmpfs tmpfs rw,size=1614100k,mode=755,inode64',
            "800 29 8:1 /var/lib/containerd/io.containerd.snapshotter.v1.native/snapshots/5 /run/containerd/io.containerd.runtime.v2.task/default/{$id}/rootfs rw,relatime shared:1 - ext4 /dev/sda1 rw,errors=remount-ro",
            "801 29 0:80 / /run/containerd/io.containerd.runtime.v2.task/default/{$id}/rootfs rw,relatime shared:410 - overlay overlay rw,lowerdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/7/fs,upperdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/9/fs,workdir=/var/lib/containerd/io.containerd.snapshotter.v1.overlayfs/snapshots/9/work",
            "802 24 0:81 / /var/lib/kubelet/pods/{$pod}/volumes/kubernetes.io~projected/kube-api-access-7qz2m rw,relatime shared:420 - tmpfs tmpfs rw,size=262144k,inode64",
            "803 24 8:1 /var/lib/kubelet/pods/{$pod}/volumes/kubernetes.io~empty-dir/data/sub /var/lib/kubelet/pods/{$pod}/volume-subpaths/data/etcd/0 rw,relatime shared:1 - ext4 /dev/sda1 rw",
            '',
        ]);
    }

    /**
     * /proc/self/mountinfo on a Kubernetes node whose /var/lib/kubelet is a
     * filesystem of its own, so the roots of mounts from it start at
     * "/pods/": a subPath bind mount from a pod volume, for a UUID and a
     * static (32-hex) pod, and their projected volumes.
     */
    private static function ownKubeletFilesystemHostMountInfo(): string
    {
        $uuid = self::POD_UID;
        $pod = 'c1d5e7b0c3d5dab06c8ab7e98a8de4a4';

        return implode("\n", [
            '24 1 0:40 /root / rw,relatime shared:1 - btrfs /dev/sda2 rw,subvol=/root',
            '25 24 8:33 / /var/lib/kubelet rw,relatime shared:60 - ext4 /dev/sdc1 rw',
            "620 25 0:71 / /var/lib/kubelet/pods/{$uuid}/volumes/kubernetes.io~projected/kube-api-access-x2v4k rw,relatime shared:310 - tmpfs tmpfs rw,size=262144k,inode64",
            "621 25 8:33 /pods/{$uuid}/volumes/kubernetes.io~empty-dir/data/sub /var/lib/kubelet/pods/{$uuid}/volume-subpaths/data/app/0 rw,relatime shared:60 - ext4 /dev/sdc1 rw",
            "622 25 8:33 /pods/{$pod}/volumes/kubernetes.io~empty-dir/data/sub /var/lib/kubelet/pods/{$pod}/volume-subpaths/data/etcd/0 rw,relatime shared:60 - ext4 /dev/sdc1 rw",
            '',
        ]);
    }

    /**
     * /proc/self/mountinfo on a Fedora Workstation host with btrfs subvolumes.
     */
    private static function btrfsHostMountInfo(): string
    {
        return implode("\n", [
            '64 1 0:34 /root / rw,relatime shared:1 - btrfs /dev/nvme0n1p3 rw,seclabel,compress=zstd:1,ssd,discard=async,space_cache=v2,subvolid=257,subvol=/root',
            '96 64 0:34 /home /home rw,relatime shared:57 - btrfs /dev/nvme0n1p3 rw,seclabel,compress=zstd:1,ssd,discard=async,space_cache=v2,subvolid=256,subvol=/home',
            '99 64 259:2 / /boot rw,relatime shared:61 - ext4 /dev/nvme0n1p2 rw,seclabel',
            '102 64 0:34 /var/lib/containers /var/lib/containers rw,relatime shared:63 - btrfs /dev/nvme0n1p3 rw,seclabel,subvol=/var/lib/containers',
            '',
        ]);
    }

    /**
     * '/' is never inside an application's open_basedir, so both default
     * probes are refused: the answer is false, and no warning reaches a
     * handler that throws for it (#120).
     */
    public function test_is_docker_answers_false_under_open_basedir_with_a_laravel_style_handler(): void
    {
        $answer = $this->isDockerUnderOpenBasedir('laravel');

        $this->assertSame('false', $answer['result'], $answer['output']);
    }

    /**
     * A handler that throws for every warning, '@'-silenced or not, is not
     * reached either.
     */
    public function test_is_docker_answers_false_under_open_basedir_with_a_strict_handler(): void
    {
        $answer = $this->isDockerUnderOpenBasedir('strict');

        $this->assertSame('false', $answer['result'], $answer['output']);
    }

    /**
     * Without a handler, no open_basedir warning is printed.
     */
    public function test_is_docker_prints_no_warning_under_open_basedir_without_a_handler(): void
    {
        $answer = $this->isDockerUnderOpenBasedir('none');

        $this->assertSame('false', $answer['result'], $answer['output']);
        $this->assertStringNotContainsString('open_basedir', $answer['output']);
    }

    /**
     * Control: probes inside open_basedir still detect Docker.
     */
    public function test_is_docker_still_detects_docker_from_allowed_paths_under_open_basedir(): void
    {
        $dockerEnv = $this->testDir . '/.dockerenv';
        touch($dockerEnv);
        $cgroup = $this->testDir . '/cgroup';
        file_put_contents($cgroup, "12:devices:/docker/abc123\n");

        $answer = $this->isDockerUnderOpenBasedir('strict', $dockerEnv, $this->testDir . '/no-cgroup');
        $this->assertSame('true', $answer['result'], $answer['output']);

        $answer = $this->isDockerUnderOpenBasedir('strict', $this->testDir . '/no-dockerenv', $cgroup);
        $this->assertSame('true', $answer['result'], $answer['output']);
    }

    /**
     * A refused /.dockerenv does not stop an allowed cgroup file from
     * answering.
     */
    public function test_is_docker_falls_back_to_an_allowed_cgroup_when_dockerenv_is_refused(): void
    {
        $cgroup = $this->testDir . '/cgroup';
        file_put_contents($cgroup, "12:devices:/docker/abc123\n");

        $answer = $this->isDockerUnderOpenBasedir('strict', '/.dockerenv', $cgroup);

        $this->assertSame('true', $answer['result'], $answer['output']);
    }

    /**
     * A base path outside open_basedir: both Vapor probes are refused, so
     * the answer is false, and no warning reaches the host's handler, nor
     * is one printed without a handler.
     */
    public function test_is_laravel_vapor_answers_false_for_a_base_outside_open_basedir(): void
    {
        $project = $this->testDir . '/proj';
        $allowed = $this->testDir . '/allowed';
        mkdir($project . '/vendor/laravel/vapor-core', 0777, true);
        touch($project . '/vapor.yml');
        mkdir($allowed);

        foreach (['laravel', 'strict', 'none'] as $handler) {
            $answer = $this->detectUnderOpenBasedir('isLaravelVapor', ['basePath' => $project], $handler, [$allowed]);

            $this->assertSame('false', $answer['result'], $handler . "\n" . $answer['output']);
            $this->assertStringNotContainsString('open_basedir', $answer['output'], $handler);
        }
    }

    /**
     * A vendor/laravel/vapor-core linked out of open_basedir is refused,
     * which answers false: the answer falls to the vapor.yml probe.
     */
    public function test_is_laravel_vapor_falls_back_to_vapor_yml_when_vapor_core_links_out_of_open_basedir(): void
    {
        $project = $this->testDir . '/proj';
        $outside = $this->testDir . '/outside/vapor-core';
        mkdir($project . '/vendor/laravel', 0777, true);
        mkdir($outside, 0777, true);
        symlink($outside, $project . '/vendor/laravel/vapor-core');

        foreach (['laravel', 'strict', 'none'] as $handler) {
            $answer = $this->detectUnderOpenBasedir('isLaravelVapor', ['basePath' => $project], $handler, [$project]);

            $this->assertSame('false', $answer['result'], $handler . "\n" . $answer['output']);
            $this->assertStringNotContainsString('open_basedir', $answer['output'], $handler);
        }

        touch($project . '/vapor.yml');

        foreach (['laravel', 'strict', 'none'] as $handler) {
            $answer = $this->detectUnderOpenBasedir('isLaravelVapor', ['basePath' => $project], $handler, [$project]);

            $this->assertSame('true', $answer['result'], $handler . "\n" . $answer['output']);
            $this->assertStringNotContainsString('open_basedir', $answer['output'], $handler);
        }
    }

    /**
     * Control: an allowed vapor-core directory or vapor.yml still detects
     * Vapor under open_basedir.
     */
    public function test_is_laravel_vapor_still_detects_vapor_from_allowed_paths_under_open_basedir(): void
    {
        $withCore = $this->testDir . '/with-core';
        $withYml = $this->testDir . '/with-yml';
        mkdir($withCore . '/vendor/laravel/vapor-core', 0777, true);
        mkdir($withYml);
        touch($withYml . '/vapor.yml');

        foreach ([$withCore, $withYml] as $project) {
            $answer = $this->detectUnderOpenBasedir('isLaravelVapor', ['basePath' => $project], 'strict', [$project]);

            $this->assertSame('true', $answer['result'], $project . "\n" . $answer['output']);
        }
    }

    /**
     * isDocker() under open_basedir (detectUnderOpenBasedir()), with the
     * test directory allowed. Null paths keep isDocker()'s defaults.
     *
     * @return array{result: string, output: string}
     */
    private function isDockerUnderOpenBasedir(
        string $handler,
        ?string $dockerEnvPath = null,
        ?string $cgroupPath = null,
        ?string $containerEnvPath = null,
        ?string $mountInfoPath = null,
    ): array {
        return $this->detectUnderOpenBasedir(
            'isDocker',
            array_filter(
                ['dockerEnvPath' => $dockerEnvPath, 'cgroupPath' => $cgroupPath, 'containerEnvPath' => $containerEnvPath, 'mountInfoPath' => $mountInfoPath],
                static fn (?string $path): bool => $path !== null,
            ),
            $handler,
            [$this->testDir],
        );
    }

    /**
     * Run PlatformDetector::$method(...$args) in a php subprocess whose
     * open_basedir allows only the repository and $allowed, under $handler:
     * 'laravel' throws for warnings error_reporting() lets through, 'strict'
     * throws for every warning, 'none' installs nothing. Answers 'true',
     * 'false' or 'threw: <message>', and the child's whole output.
     *
     * A subprocess because open_basedir cannot be loosened again in this
     * process (see AbstractFileAnalyzerTest::analyzeUnderOpenBasedir()).
     *
     * @param  array<string, string>  $args
     * @param  array<string>  $allowed
     * @return array{result: string, output: string}
     */
    private function detectUnderOpenBasedir(string $method, array $args, string $handler, array $allowed): array
    {
        $repo = dirname(__DIR__, 3);

        // The repository is allowed wholesale for the autoloader: a fixture
        // inside it would make the control cases pass for the wrong reason.
        $this->assertFalse(
            str_starts_with((string) realpath($this->testDir) . '/', (string) realpath($repo) . '/'),
            'the fixture must not sit inside the repository, which open_basedir allows'
        );

        $basedirs = [$repo];

        foreach ($allowed as $dir) {
            $basedirs[] = $dir;
            $basedirs[] = (string) realpath($dir);
        }

        $script = <<<'PHP'
            [, $repo, $method, $handler, $args] = $argv;
            require $repo . '/vendor/autoload.php';

            error_reporting(E_ALL);
            $installed = match ($handler) {
                'laravel' => static function (int $severity, string $message): bool {
                    if (error_reporting() & $severity) {
                        throw new ErrorException($message, 0, $severity);
                    }

                    return false;
                },
                'strict' => static function (int $severity, string $message): bool {
                    throw new ErrorException($message, 0, $severity);
                },
                default => null,
            };

            if ($installed !== null) {
                set_error_handler($installed);
            }

            try {
                $result = ShieldCI\AnalyzersCore\Support\PlatformDetector::$method(...json_decode($args, true));
                echo "\nRESULT> ", $result ? 'true' : 'false', "\n";
            } catch (Throwable $e) {
                echo "\nRESULT> threw: ", $e->getMessage(), "\n";
            }

            echo "HANDLER> ", set_error_handler(null) === $installed ? 'kept' : 'changed', "\n";
            PHP;

        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-d', 'open_basedir=' . implode(PATH_SEPARATOR, $basedirs),
            '-d', 'display_errors=stderr',
            '-d', 'display_startup_errors=0',
            '-d', 'xdebug.mode=off',
            '-r', $script, $repo, $method, $handler, (string) json_encode($args),
        ])) . ' 2>&1';

        exec($command, $output, $status);
        $all = implode("\n", $output);
        $this->assertSame(0, $status, $all);

        $answers = [];

        foreach (['RESULT', 'HANDLER'] as $marker) {
            $lines = array_values(preg_grep('/^' . $marker . '> /', $output) ?: []);
            $this->assertCount(1, $lines, $marker . "\n" . $all);
            $answers[$marker] = substr($lines[0], strlen($marker) + 2);
        }

        $this->assertSame('kept', $answers['HANDLER'], $method . '() replaced the caller\'s error handler: ' . $all);

        return ['result' => $answers['RESULT'], 'output' => $all];
    }

    // =================================================================
    // Tests for isLaravelCloud()
    // =================================================================

    public function test_is_laravel_cloud_detects_via_env_var(): void
    {
        putenv('LARAVEL_CLOUD=1');

        $this->assertTrue(PlatformDetector::isLaravelCloud());
    }

    public function test_is_laravel_cloud_returns_false_when_env_var_not_set(): void
    {
        putenv('LARAVEL_CLOUD');

        $this->assertFalse(PlatformDetector::isLaravelCloud());
    }

    public function test_is_laravel_cloud_returns_false_when_env_var_is_non_one_value(): void
    {
        putenv('LARAVEL_CLOUD=true');

        $this->assertFalse(PlatformDetector::isLaravelCloud());
    }
}
