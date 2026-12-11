<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Detects deployment platforms and runtime environments.
 *
 * Provides static methods to detect various Laravel deployment platforms
 * and hosting environments to enable platform-specific analysis logic.
 */
class PlatformDetector
{
    /**
     * The most of /proc/self/cgroup or /proc/self/mountinfo isDocker()
     * reads: 64 KiB, far beyond a container's own (a few dozen lines), as
     * AbstractFileAnalyzer bounds its .env read. A signal past it goes
     * unread (see readProcFile()).
     */
    private const PROC_FILE_READ_LIMIT = 65536;

    /**
     * A cgroup path segment that names a container, matched whole:
     * - "docker", "kubepods", "containerd": the parent cgroup of the
     *   cgroupfs driver (/docker/<id>, /kubepods/besteffort/pod<uid>/<id>);
     * - "kubepods.slice", "kubepods-<qos>[-pod<uid>].slice": kubelet's slices
     *   under the systemd driver;
     * - "<runtime>-<64 hex>.scope" for docker, cri-containerd, crio and
     *   libpod (Podman): a container's scope under the systemd driver.
     * Host units - docker.service, containerd.service, docker-cleanup.service,
     * docker.socket - match none of these.
     */
    private const CGROUP_CONTAINER_SEGMENT = '/^(?:docker|containerd|kubepods(?:(?:-[0-9a-z_]+)*\.slice)?|(?:docker|cri-containerd|crio|libpod)-[0-9a-f]{64}\.scope)$/';

    /**
     * A mount root (mountinfo field 4) that only a container is given, by
     * the file a runtime bind-mounts into it from its state directory:
     * - Docker: <data-root>/containers/<64 hex>/{hostname,hosts,resolv.conf},
     *   wherever the data root is (or whichever filesystem holds it, so the
     *   root may start at "/containers/"); nerdctl the same with one
     *   namespace segment before the id (.../containers/default/<64 hex>/);
     * - kubelet: /var/lib/kubelet/pods/<pod uid>/etc-hosts and
     *   .../containers/<name>/<id> (the termination log), the UID a UUID or,
     *   for a static pod, the 32-hex hash of its manifest; the root starts
     *   at "/pods/" when /var/lib/kubelet is a filesystem of its own;
     * - Podman and CRI-O: .../overlay-containers/<64 hex>/userdata/...
     * A host's own mount table has none: a runtime makes these mounts in the
     * container's mount namespace, and the host's mounts under the same
     * directories (container shm, kubelet volumes and subPaths) have other
     * roots. The files are matched to the end of the root (D: a decoded
     * \012 left at the end is no file name's end); the kubelet containers/
     * and userdata/ alternatives are directory prefixes and need no anchor.
     */
    private const MOUNT_ROOT_CONTAINER_SOURCE = '#/containers/(?:[^/]+/)?[0-9a-f]{64}/(?:hostname|hosts|resolv\.conf)$'
        .'|/pods/(?:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-f]{32})/(?:etc-hosts$|containers/)'
        .'|/overlay-containers/[0-9a-f]{64}/userdata/#D';

    /**
     * An overlay layer directory of the "/" mount that sits in a container
     * image store: Docker's <data-root>/overlay2, containerd's overlayfs
     * snapshotter (also under k3s, and Docker's containerd image store), or
     * containers/storage's overlay (Podman, CRI-O). The overlay roots of
     * immutable hosts (composefs, live images) are elsewhere. Layer lists
     * are ":"-separated, so a segment may follow ":" as well as "/".
     */
    private const OVERLAY_ROOT_CONTAINER_LAYER = '#(?:^|[/:])(?:docker/overlay2|io\.containerd\.snapshotter\.v1\.overlayfs|containers/storage/overlay)/#';

    /**
     * The root (mountinfo field 4) of a "/" mount that is a whole snapshot
     * or layer directory of an image store that mounts it as a container's
     * root rather than building an overlay from it:
     * - containerd's native snapshotter, bind-mounted:
     *   .../io.containerd.snapshotter.v1.native/snapshots/<n>;
     * - containerd's btrfs snapshotter, the snapshot's subvolume mounted by
     *   subvolid: .../io.containerd.snapshotter.v1.btrfs/active/<n>, or
     *   view/<n> for a read-only one (committed snapshots/<n> are image
     *   layers, never a root);
     * - Docker's vfs storage driver, bind-mounted: <data-root>/vfs/dir/<64 hex>,
     *   anchored on "docker", the last segment of the default data root
     *   (/var/lib/docker, or ~/.local/share/docker rootless);
     * - containers/storage's vfs driver (Podman, CRI-O), bind-mounted:
     *   .../containers/storage/vfs/dir/<64 hex>.
     * containerd's ids are decimal sequence numbers, under any containerd
     * root (k3s, Docker's containerd image store). The root is relative to
     * the filesystem that holds it - for btrfs, to its top level - so it may
     * start at "/io.containerd..." when the containerd root is a filesystem
     * of its own, and is exactly "/vfs/dir/<64 hex>" when a Docker data root
     * or a storage graph root is a filesystem of its own. The root ends at
     * the id (D: not before a newline a decoded \012 left at the end): a
     * runtime mounts the directory itself, never a subdirectory of it. Only
     * a "/" mount counts, as a host may mount the same directory elsewhere
     * (containerd's task rootfs, an admin inspecting a layer).
     */
    private const ROOT_MOUNT_CONTAINER_SNAPSHOT = '#(?:/io\.containerd\.snapshotter\.v1\.(?:native/snapshots|btrfs/(?:active|view))/[0-9]+|(?:^|/docker|/containers/storage)/vfs/dir/[0-9a-f]{64})$#D';

    /**
     * Check if Laravel Vapor is installed/being used.
     *
     * Laravel Vapor uses serverless architecture (AWS Lambda) which is
     * incompatible with long-running processes like Horizon, scheduled tasks,
     * and traditional queue workers.
     *
     * Detection methods:
     * 1. Runtime class existence (most reliable for active Vapor deployments)
     * 2. Package directory existence (detects Vapor installation)
     * 3. Configuration file existence (detects Vapor project setup)
     *
     * The two filesystem probes run quietly (QuietProbe::run()): a base path
     * outside open_basedir, or a vendor/laravel/vapor-core linked out of
     * it, is refused without a warning reaching the host's handler. A
     * refused probe answers false - nothing past open_basedir can be seen -
     * so a refused vapor-core falls to the vapor.yml probe (#120).
     *
     * @param  string  $basePath  The application base path
     * @return bool True if Laravel Vapor is detected
     *
     * @see https://github.com/laravel/vapor-core
     */
    public static function isLaravelVapor(string $basePath): bool
    {
        // Check if Vapor runtime is loaded (active Vapor deployment)
        if (class_exists(\Laravel\Vapor\Runtime\LambdaRuntime::class)) {
            return true;
        }

        // Check if vapor-core package exists in vendor
        $vaporCorePath = $basePath.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'laravel'.DIRECTORY_SEPARATOR.'vapor-core';

        if (QuietProbe::run(static fn (): bool => is_dir($vaporCorePath))) {
            return true;
        }

        // Check for vapor.yml configuration file (indicates Vapor project)
        $vaporConfigPath = $basePath.DIRECTORY_SEPARATOR.'vapor.yml';

        return QuietProbe::run(static fn (): bool => file_exists($vaporConfigPath));
    }

    /**
     * Check if running in a serverless environment.
     *
     * Detects various serverless platforms that use ephemeral containers
     * or functions (AWS Lambda, Google Cloud Functions, Azure Functions, etc.).
     *
     * This method performs runtime-only detection using environment variables
     * and loaded classes. It does not check filesystem for project configuration.
     *
     * @return bool True if serverless runtime environment is detected
     */
    public static function isServerless(): bool
    {
        // AWS Lambda (including Vapor runtime)
        if (
            getenv('AWS_LAMBDA_FUNCTION_NAME') !== false ||
            getenv('AWS_EXECUTION_ENV') !== false ||
            getenv('VAPOR_SSM_PATH') !== false ||
            class_exists(\Laravel\Vapor\Runtime\LambdaRuntime::class)
        ) {
            return true;
        }

        // Google Cloud Functions / Cloud Run
        if (
            getenv('K_SERVICE') !== false ||
            getenv('FUNCTION_TARGET') !== false
        ) {
            return true;
        }

        // Azure Functions / Azure Container Apps
        if (
            getenv('FUNCTIONS_WORKER_RUNTIME') !== false ||
            getenv('WEBSITE_INSTANCE_ID') !== false
        ) {
            return true;
        }

        return false;
    }

    /**
     * Check if running inside a Docker container.
     *
     * Despite the name, any OCI container counts: Docker, Podman, containerd
     * (Kubernetes, k3s, nerdctl) and CRI-O. Detection order, first match wins:
     * 1. /.dockerenv - created by the Docker daemon in every container
     * 2. /run/.containerenv - created by Podman and Buildah in every container
     * 3. /proc/self/cgroup - a cgroup path naming a container (see
     *    CGROUP_CONTAINER_SEGMENT). A whole path segment must match, so a
     *    host process in a unit such as docker.service, containerd.service
     *    or docker-cleanup.service is not taken for a container.
     * 4. /proc/self/mountinfo - for cgroup v2 with a private cgroup
     *    namespace, where the cgroup file reads only "0::/" (#123). A
     *    container's mount table names its runtime's state directories: the
     *    files bind-mounted into it (MOUNT_ROOT_CONTAINER_SOURCE), the
     *    image layers of its overlay root (OVERLAY_ROOT_CONTAINER_LAYER),
     *    or, on a store that mounts a snapshot as the root instead of an
     *    overlay (containerd's native and btrfs snapshotters, the vfs
     *    drivers), the snapshot or layer directory that is its root
     *    (ROOT_MOUNT_CONTAINER_SNAPSHOT, #180).
     *
     * Deliberately not signals: an overlay root by itself (immutable hosts -
     * Fedora Atomic, ostree with composefs, live images - boot from one), and
     * environment variables (any process can set them, and runtimes set none
     * reliably).
     *
     * Note: Cloud implies Docker, but Docker does NOT imply Cloud. Use isLaravelCloud()
     * for Cloud-specific logic; use this only for checks that are genuinely
     * "not applicable inside any container" (e.g. OS-level hardening analyzers).
     *
     * Every probe sits under '/', which open_basedir never allows, and there
     * each stat warns. They run quietly (QuietProbe::run()), so no host handler
     * sees the warning. A refused probe answers false, so the method answers
     * from whatever it can see (#120). The two files are read the same way,
     * and only when they are regular files: a directory, a FIFO or a read
     * refused past the stat gives no signal, and the read stops at
     * PROC_FILE_READ_LIMIT (see readProcFile()).
     *
     * @param  string  $dockerEnvPath     Override for testing (default: /.dockerenv)
     * @param  string  $cgroupPath        Override for testing (default: /proc/self/cgroup)
     * @param  string  $containerEnvPath  Override for testing (default: /run/.containerenv)
     * @param  string  $mountInfoPath     Override for testing (default: /proc/self/mountinfo)
     */
    public static function isDocker(
        string $dockerEnvPath = '/.dockerenv',
        string $cgroupPath = '/proc/self/cgroup',
        string $containerEnvPath = '/run/.containerenv',
        string $mountInfoPath = '/proc/self/mountinfo',
    ): bool {
        foreach ([$dockerEnvPath, $containerEnvPath] as $marker) {
            if (QuietProbe::run(static fn (): bool => file_exists($marker))) {
                return true;
            }
        }

        if (self::cgroupNamesContainer(self::readProcFile($cgroupPath) ?? '')) {
            return true;
        }

        return self::mountInfoNamesContainer(self::readProcFile($mountInfoPath) ?? '');
    }

    /**
     * Check if running on Laravel Cloud.
     *
     * Uses the LARAVEL_CLOUD=1 env var, which Cloud sets on all compute types
     * (web, worker, scheduled task). This is the sole detection signal — no
     * fallback — because Cloud declined to commit to stability of any other
     * runtime fingerprint. A missing env var produces visible false positives,
     * which is preferable to a stale fallback producing silent misbehaviour.
     *
     * @see https://cloud.laravel.com/docs/environments
     */
    public static function isLaravelCloud(): bool
    {
        return getenv('LARAVEL_CLOUD') === '1';
    }

    /**
     * Whether a line of /proc/self/cgroup ("<id>:<controllers>:<path>")
     * has a path with a segment naming a container.
     */
    private static function cgroupNamesContainer(string $cgroup): bool
    {
        foreach (explode("\n", $cgroup) as $line) {
            $fields = explode(':', $line, 3);

            if (count($fields) === 3 && preg_grep(self::CGROUP_CONTAINER_SEGMENT, explode('/', $fields[2])) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a line of /proc/self/mountinfo shows a mount only a container
     * has: a mount whose root (field 4) is a file a runtime bind-mounts into
     * its containers, a "/" mount whose root is a snapshot or layer
     * directory of an image store that builds no overlay, or a "/" mount
     * whose overlay layers (lowerdir, lowerdir+ or upperdir in the super
     * options) sit in a runtime's image store.
     *
     * Per proc(5) the fields are separated by single spaces, a variable
     * number of optional fields ends at a lone "-", and three fields follow
     * it: filesystem type, source and super options. A space, tab, newline
     * or backslash in a field is written as an octal escape (\040, \011,
     * \012, \134), as is a comma in an overlay layer path (\054), so each
     * field - and each super option, once split at its commas - is decoded
     * after splitting. A line of any other shape is skipped.
     */
    private static function mountInfoNamesContainer(string $mountInfo): bool
    {
        foreach (explode("\n", $mountInfo) as $line) {
            $fields = explode(' ', $line);
            // The separator follows the six fixed fields and any optional ones.
            $separator = array_search('-', array_slice($fields, 6), true);

            if ($separator === false || ! isset($fields[$separator + 9])) {
                continue;
            }

            if (preg_match(self::MOUNT_ROOT_CONTAINER_SOURCE, self::decodeMountField($fields[3])) === 1) {
                return true;
            }

            if (self::decodeMountField($fields[4]) !== '/') {
                continue;
            }

            if (preg_match(self::ROOT_MOUNT_CONTAINER_SNAPSHOT, self::decodeMountField($fields[3])) === 1) {
                return true;
            }

            foreach (explode(',', $fields[$separator + 9]) as $option) {
                [$key, $value] = explode('=', $option, 2) + [1 => ''];

                if (in_array($key, ['lowerdir', 'lowerdir+', 'upperdir'], true)
                    && preg_match(self::OVERLAY_ROOT_CONTAINER_LAYER, self::decodeMountField($value)) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * $field with mountinfo's octal escapes (a backslash and three octal
     * digits) decoded.
     */
    private static function decodeMountField(string $field): string
    {
        return preg_replace_callback(
            '/\x5C([0-7]{3})/',
            static fn (array $match): string => chr((int) octdec($match[1]) & 0xFF),
            $field,
        ) ?? $field;
    }

    /**
     * The whole lines in the first PROC_FILE_READ_LIMIT bytes of $path, or
     * null when it is no regular file or cannot be read.
     *
     * Fenced like the stats in isDocker(): a host handler may throw on any
     * warning, and a read refused past the stat (open_basedir) or of a
     * directory warns. Only a regular file (is_file() follows symlinks) is
     * read: opening a FIFO blocks until a writer comes, and a device such
     * as /dev/zero never ends. One byte past the limit is read, so a line
     * ending exactly at the limit is kept whole; any line the limit cuts in
     * two is dropped rather than read as its first bytes (a cut
     * "/docker-cleanup.service" would read as "/docker").
     */
    private static function readProcFile(string $path): ?string
    {
        if (! QuietProbe::run(static fn (): bool => is_file($path))) {
            return null;
        }

        // RegularFile::read() opens without blocking and reads only a regular file, so a path
        // that becomes a FIFO after the is_file() guard is no answer either (#238).
        $content = RegularFile::read($path, self::PROC_FILE_READ_LIMIT + 1);

        if ($content === null) {
            return null;
        }

        if (strlen($content) > self::PROC_FILE_READ_LIMIT) {
            $content = substr($content, 0, (int) strrpos($content, "\n"));
        }

        return $content;
    }
}
