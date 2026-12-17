<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\PathHelper;

class PathHelperTest extends TestCase
{
    // =========================================================================
    // relativeTo() - ShieldCI/analyzers-core#58
    //
    // These pin the behaviour AbstractAnalyzer::getRelativePath() had before the
    // extraction, so the move stays a refactor. The cases below the second
    // banner are the ones neither abstract covered.
    // =========================================================================

    public function test_returns_the_file_when_the_base_path_is_empty(): void
    {
        $this->assertSame(
            '/var/www/project/src/File.php',
            PathHelper::relativeTo('/var/www/project/src/File.php', '')
        );
    }

    public function test_returns_the_file_when_the_base_path_is_dot(): void
    {
        $this->assertSame(
            '/var/www/project/src/File.php',
            PathHelper::relativeTo('/var/www/project/src/File.php', '.')
        );
    }

    public function test_strips_a_leading_dot_slash_run_when_the_base_path_is_dot(): void
    {
        // The walk spells every path under the base '.' with a leading './'.
        foreach (['./src/File.php', '././src/File.php', './/src/File.php', './/.//src/File.php'] as $file) {
            $this->assertSame('src/File.php', PathHelper::relativeTo($file, '.'), $file);
        }

        // Stripped, it is normalised as any other hit is.
        $this->assertSame('src/File.php', PathHelper::relativeTo('./src' . chr(92) . 'File.php', '.'));
        // Only a leading '.' segment goes.
        $this->assertSame('../x/File.php', PathHelper::relativeTo('./../x/File.php', '.'));
        $this->assertSame('.env', PathHelper::relativeTo('./.env', '.'));
    }

    public function test_leaves_a_path_with_no_leading_dot_slash_alone_when_the_base_path_is_dot(): void
    {
        foreach (['src/File.php', '.env', '../x/File.php', '..', '.', '.' . chr(92) . 'src' . chr(92) . 'File.php'] as $file) {
            $this->assertSame($file, PathHelper::relativeTo($file, '.'), $file);
        }
    }

    public function test_strips_the_base_path(): void
    {
        $this->assertSame(
            'src/File.php',
            PathHelper::relativeTo('/var/www/project/src/File.php', '/var/www/project')
        );
    }

    public function test_handles_a_trailing_slash_in_the_base_path(): void
    {
        $this->assertSame(
            'src/File.php',
            PathHelper::relativeTo('/var/www/project/src/File.php', '/var/www/project/')
        );
    }

    public function test_handles_windows_backslashes(): void
    {
        $this->assertSame(
            'src/File.php',
            PathHelper::relativeTo('C:\\Projects\\myapp\\src\\File.php', 'C:\\Projects\\myapp')
        );
    }

    public function test_handles_a_forward_slash_base_against_a_backslash_file(): void
    {
        $this->assertSame(
            'src/File.php',
            PathHelper::relativeTo('C:\\Projects\\myapp\\src\\File.php', 'C:/Projects/myapp')
        );
    }

    public function test_returns_the_original_when_the_file_is_not_under_the_base_path(): void
    {
        $this->assertSame(
            '/var/www/project2/src/File.php',
            PathHelper::relativeTo('/var/www/project2/src/File.php', '/var/www/project1')
        );
    }

    public function test_handles_nested_directories(): void
    {
        $this->assertSame(
            'app/Http/Controllers/UserController.php',
            PathHelper::relativeTo('/var/www/project/app/Http/Controllers/UserController.php', '/var/www/project')
        );
    }

    public function test_normalises_slashes_in_the_answer(): void
    {
        $result = PathHelper::relativeTo('/var/www/project/src\\File.php', '/var/www/project');

        $this->assertSame('src/File.php', $result);
        $this->assertStringNotContainsString('\\', $result);
    }

    public function test_handles_a_file_in_the_root_of_the_base_path(): void
    {
        $this->assertSame(
            'README.md',
            PathHelper::relativeTo('/var/www/project/README.md', '/var/www/project')
        );
    }

    public function test_is_case_sensitive(): void
    {
        $this->assertSame(
            '/var/www/project/src/File.php',
            PathHelper::relativeTo('/var/www/project/src/File.php', '/var/www/Project')
        );
    }

    // =========================================================================
    // Cases neither abstract covered before the extraction.
    // =========================================================================

    public function test_handles_a_trailing_backslash_in_the_base_path(): void
    {
        // base_path() on Windows can hand back a trailing separator, and
        // setBasePath() only rtrims '/', so the backslash survives to here.
        $this->assertSame(
            'src/File.php',
            PathHelper::relativeTo('C:\\Projects\\myapp\\src\\File.php', 'C:\\Projects\\myapp\\')
        );
    }

    public function test_handles_a_backslash_base_against_a_forward_slash_file(): void
    {
        $this->assertSame(
            'src/File.php',
            PathHelper::relativeTo('C:/Projects/myapp/src/File.php', 'C:\\Projects\\myapp')
        );
    }

    public function test_handles_the_mixed_separators_spl_file_info_produces(): void
    {
        // getFilesToAnalyze() joins the scan root with a literal '/', while
        // SplFileInfo::getPathname() joins with DIRECTORY_SEPARATOR - so a real
        // Windows run produces exactly this shape.
        $this->assertSame(
            'vendor/package/File.php',
            PathHelper::relativeTo('C:/Projects/myapp\\vendor\\package\\File.php', 'C:\\Projects\\myapp')
        );
    }

    public function test_does_not_match_a_file_equal_to_the_base_path(): void
    {
        // The appended separator is what makes the base path itself a miss.
        $this->assertSame(
            '/var/www/project',
            PathHelper::relativeTo('/var/www/project', '/var/www/project')
        );
    }

    public function test_does_not_match_a_sibling_directory_sharing_a_prefix(): void
    {
        // Without the appended separator this would answer '2/src/File.php'.
        $this->assertSame(
            '/var/www/project2/src/File.php',
            PathHelper::relativeTo('/var/www/project2/src/File.php', '/var/www/project')
        );
    }

    public function test_keeps_the_original_spelling_on_a_miss(): void
    {
        // Callers tell a hit from a miss by identity, so a miss must not come
        // back normalised.
        $this->assertSame(
            'D:\\other\\src\\File.php',
            PathHelper::relativeTo('D:\\other\\src\\File.php', 'C:\\Projects\\myapp')
        );
    }

    public function test_treats_zero_as_a_real_base_path(): void
    {
        // AbstractFileAnalyzer used empty(), which read '0' as "no base path".
        // The surviving implementation compares against '' exactly.
        $this->assertSame('src/File.php', PathHelper::relativeTo('0/src/File.php', '0'));
    }

    // =========================================================================
    // join() - ShieldCI/analyzers-core#62
    //
    // The inverse of relativeTo(), sharing its trim charlist so a base path one
    // accepts is a base path the other accepts. It replaces the literal-'/'
    // joins in AbstractFileAnalyzer, AbstractAnalyzer::buildPath() and
    // ConfigFileHelper::getConfigPath().
    // =========================================================================

    public function test_join_answers_the_path_unchanged_for_an_empty_base(): void
    {
        $this->assertSame('src/File.php', PathHelper::join('', 'src/File.php'));
    }

    public function test_join_answers_the_base_for_an_empty_path(): void
    {
        // '' is how callers spell "the base path itself" - getFilesToAnalyze()
        // defaults to it when setPaths() was never called.
        $this->assertSame('/var/www/project', PathHelper::join('/var/www/project', ''));
    }

    public function test_join_trims_a_trailing_forward_slash_off_the_base(): void
    {
        $this->assertSame('/var/www/project/src', PathHelper::join('/var/www/project/', 'src'));
    }

    public function test_join_trims_a_trailing_backslash_off_the_base(): void
    {
        // setBasePath() used to rtrim '/' only, so a Windows base handed in as
        // 'C:\app\' reached the join with its separator still attached.
        $this->assertSame('C:\\Projects\\myapp/src', PathHelper::join('C:\\Projects\\myapp\\', 'src'));
    }

    public function test_join_does_not_double_a_separator_on_a_rooted_segment(): void
    {
        $this->assertSame('/var/www/project/src', PathHelper::join('/var/www/project', '/src'));
    }

    public function test_join_strips_a_leading_backslash_off_the_segment_on_windows(): void
    {
        $this->assertSame('/var/www/project/src', PathHelper::join('/var/www/project', '\\src', windows: true));
        $this->assertSame('/var/www/project/src', PathHelper::join('/var/www/project', '\\\\src', windows: true));
        $this->assertSame('/var/www/project/src', PathHelper::join('/var/www/project', '\\/src', windows: true));
        $this->assertSame('C:\\proj/app', PathHelper::join('C:\\proj', '\\app', windows: true));
    }

    // =========================================================================
    // join() and a leading backslash on POSIX - ShieldCI/analyzers-core#242
    //
    // On POSIX '\' is an ordinary filename byte, so '\w' names a directory
    // called '\w'. Trimming it as a separator joined '\w' on as 'w', and the
    // analyzer walked a different directory or recorded the entry missing.
    // =========================================================================

    public function test_join_keeps_a_leading_backslash_on_posix(): void
    {
        $this->assertSame('/var/www/project/\\w', PathHelper::join('/var/www/project', '\\w', windows: false));
        $this->assertSame('/var/www/project/\\\\w', PathHelper::join('/var/www/project', '\\\\w', windows: false));
        $this->assertSame('/var/www/project/\\w/Http', PathHelper::join('/var/www/project', '\\w/Http', windows: false));
        $this->assertSame('/\\w', PathHelper::join('/', '\\w', windows: false));
    }

    public function test_join_trims_only_forward_slashes_before_a_backslash_on_posix(): void
    {
        // Only '/' leads on POSIX, so the '\' after it starts the name.
        $this->assertSame('/b/\\w', PathHelper::join('/b', '/\\w', windows: false));
        $this->assertSame('/b/\\w', PathHelper::join('/b', '//\\w', windows: false));
        $this->assertSame('/\\w', PathHelper::join('', '/\\w', windows: false));
        // On Windows the whole run is separators, as before.
        $this->assertSame('/b/w', PathHelper::join('/b', '/\\w', windows: true));
        $this->assertSame('/\\w', PathHelper::join('', '/\\w', windows: true));
    }

    public function test_join_answers_a_leading_backslash_path_as_itself_for_an_empty_base(): void
    {
        // The answer the empty-base branch gave before #242, and still gives
        // on Windows: with no base, '\w' is '\w' on either platform.
        $this->assertSame('\\w', PathHelper::join('', '\\w', windows: false));
        $this->assertSame('\\w', PathHelper::join('', '\\w', windows: true));
        $this->assertSame('\\', PathHelper::join('', '\\', windows: false));
        $this->assertSame('\\', PathHelper::join('', '\\', windows: true));
    }

    public function test_join_does_not_leave_a_leading_slash_where_a_backslash_dot_segment_collapsed_on_posix(): void
    {
        // withoutDotSegments() still folds '\.' as a '.' segment, which
        // exposed the '/' after it once the '\' was no longer trimmed: the
        // join came back with '//', a second spelling of the same file.
        $this->assertSame('/b/w', PathHelper::join('/b', '\\./w', windows: false));
        $this->assertSame('/b/w', PathHelper::join('/b', '\\.\\./w', windows: false));
        $this->assertSame('/b/w', PathHelper::join('/b', '/\\./w', windows: false));
        // With no base it must not come back rooted at '/'.
        $this->assertSame('w', PathHelper::join('', '\\./w', windows: false));
        $this->assertSame('/w', PathHelper::join('', '/\\./w', windows: false));
        // Windows, as before.
        $this->assertSame('/b/w', PathHelper::join('/b', '\\./w', windows: true));
        $this->assertSame('\\w', PathHelper::join('', '\\./w', windows: true));
    }

    public function test_join_keeps_a_backslash_after_a_leading_dot_slash_segment_on_posix(): void
    {
        // A '.' segment ended by '/' takes only the '/' run on POSIX: the '\'
        // after it starts the name. It used to take the whole '/\' run.
        $bs = chr(92);
        $this->assertSame('/b/' . $bs . 'w', PathHelper::join('/b', './' . $bs . 'w', windows: false));
        $this->assertSame('/b/' . $bs . 'w', PathHelper::join('/b', './/' . $bs . 'w', windows: false));
        $this->assertSame('/b/' . $bs . 'w', PathHelper::join('/b', '/./' . $bs . 'w', windows: false));
        $this->assertSame($bs . 'w', PathHelper::join('', './' . $bs . 'w', windows: false));
        // Controls: '.' then '\' is still a '.' segment (#84), and './app' is 'app'.
        $this->assertSame('/b/app', PathHelper::join('/b', '.' . $bs . 'app', windows: false));
        $this->assertSame('/b/app', PathHelper::join('/b', './app', windows: false));
        // Windows, as before: every separator after the '.' goes.
        $this->assertSame('/b/w', PathHelper::join('/b', './' . $bs . 'w', windows: true));
        $this->assertSame('/b/w', PathHelper::join('/b', '/./' . $bs . 'w', windows: true));
        $this->assertSame('/b/app', PathHelper::join('/b', '.' . $bs . 'app', windows: true));
    }

    public function test_join_still_trims_leading_forward_slashes_on_posix(): void
    {
        // Controls: only a '\'-led segment changed on POSIX.
        $this->assertSame('/var/www/project/app', PathHelper::join('/var/www/project', '/app', windows: false));
        $this->assertSame('/var/www/project/app', PathHelper::join('/var/www/project', 'app', windows: false));
        $this->assertSame('/var/www/project/app', PathHelper::join('/var/www/project', '//app', windows: false));
        $this->assertSame('/app', PathHelper::join('', '/app', windows: false));
        $this->assertSame('app', PathHelper::join('', 'app', windows: false));
    }

    public function test_join_keeps_a_base_of_only_separators_anchored_at_the_root(): void
    {
        // rtrim() takes a base of '/' down to nothing; answering 'src' would
        // turn an absolute scan root into a relative one.
        $this->assertSame('/src', PathHelper::join('/', 'src'));
    }

    public function test_join_answers_the_root_for_a_separator_base_and_an_empty_path(): void
    {
        $this->assertSame('/', PathHelper::join('/', ''));
    }

    public function test_join_treats_zero_as_a_real_base_path(): void
    {
        // Same empty()-on-a-path-string trap relativeTo() avoids: '0' is falsy.
        $this->assertSame('0/src', PathHelper::join('0', 'src'));
    }

    // =========================================================================
    // join() and '.' segments - ShieldCI/analyzers-core#84
    //
    // Exclude patterns are anchored relative globs ('vendor/*'), so a scan root
    // spelled '/project/.' relativised to './vendor/...' and slipped past every
    // one of them. A segment that is exactly '.' now collapses; '..', dot-files
    // and dot-dirs do not.
    // =========================================================================

    public function test_join_answers_the_base_for_a_dot_path(): void
    {
        $this->assertSame('/var/www/project', PathHelper::join('/var/www/project', '.'));
    }

    public function test_join_answers_the_base_for_a_dot_slash_path(): void
    {
        $this->assertSame('/var/www/project', PathHelper::join('/var/www/project', './'));
    }

    public function test_join_answers_the_base_for_a_dot_backslash_path(): void
    {
        $this->assertSame('/var/www/project', PathHelper::join('/var/www/project', '.\\'));
    }

    public function test_join_answers_the_base_for_a_run_of_dot_segments(): void
    {
        $this->assertSame('/var/www/project', PathHelper::join('/var/www/project', './.'));
        $this->assertSame('/var/www/project', PathHelper::join('/var/www/project', '././'));
        $this->assertSame('/var/www/project', PathHelper::join('/var/www/project', '.\\./'));
    }

    public function test_join_strips_a_leading_dot_slash_segment(): void
    {
        $this->assertSame('/var/www/project/app', PathHelper::join('/var/www/project', './app'));
    }

    public function test_join_strips_repeated_leading_dot_segments(): void
    {
        $this->assertSame('/var/www/project/app', PathHelper::join('/var/www/project', '././app'));
    }

    public function test_join_strips_a_leading_dot_backslash_segment_on_a_windows_base(): void
    {
        $this->assertSame('C:\\proj/app', PathHelper::join('C:\\proj', '.\\app'));
    }

    public function test_join_collapses_an_inner_dot_segment(): void
    {
        $this->assertSame('/var/www/project/app/Http', PathHelper::join('/var/www/project', 'app/./Http'));
    }

    public function test_join_collapses_an_inner_backslash_dot_segment(): void
    {
        $this->assertSame('C:\\proj/app\\Http', PathHelper::join('C:\\proj', 'app\\.\\Http'));
    }

    public function test_join_collapses_inner_dot_segments_between_mixed_separators(): void
    {
        // The separator after the '.' survives; the one before it goes with it.
        $this->assertSame('/var/www/project/app\\Http', PathHelper::join('/var/www/project', 'app/.\\Http'));
        $this->assertSame('/var/www/project/app/Http', PathHelper::join('/var/www/project', 'app\\./Http'));
    }

    public function test_join_collapses_a_run_of_inner_dot_segments(): void
    {
        $this->assertSame('/var/www/project/app/Http', PathHelper::join('/var/www/project', 'app/././Http'));
    }

    public function test_join_collapses_a_trailing_dot_segment(): void
    {
        $this->assertSame('/var/www/project/app', PathHelper::join('/var/www/project', 'app/.'));
    }

    public function test_join_leaves_a_dot_file_alone(): void
    {
        $this->assertSame('/var/www/project/.env', PathHelper::join('/var/www/project', '.env'));
    }

    public function test_join_leaves_a_dot_directory_alone(): void
    {
        $this->assertSame('/var/www/project/.github/x', PathHelper::join('/var/www/project', '.github/x'));
        $this->assertSame('/var/www/project/app/.github', PathHelper::join('/var/www/project', 'app/.github'));
    }

    public function test_join_leaves_a_parent_segment_alone(): void
    {
        $this->assertSame('/var/www/project/..', PathHelper::join('/var/www/project', '..'));
        $this->assertSame('/var/www/project/../x', PathHelper::join('/var/www/project', '../x'));
        $this->assertSame('/var/www/project/app/..', PathHelper::join('/var/www/project', 'app/..'));
    }

    public function test_join_leaves_a_dotted_name_alone(): void
    {
        $this->assertSame('/var/www/project/a.b', PathHelper::join('/var/www/project', 'a.b'));
        $this->assertSame('/var/www/project/a./b', PathHelper::join('/var/www/project', 'a./b'));
    }

    public function test_join_leaves_an_interior_double_separator_alone(): void
    {
        $this->assertSame('/var/www/project/app//Http', PathHelper::join('/var/www/project', 'app//./Http'));
    }

    public function test_join_answers_the_root_for_a_separator_base_and_a_dot_path(): void
    {
        $this->assertSame('/', PathHelper::join('/', '.'));
        $this->assertSame('/app', PathHelper::join('/', './app'));
    }

    public function test_join_answers_dot_for_an_empty_base_and_a_dot_path(): void
    {
        // With no base there is nothing for '.' to collapse onto, and '' is not
        // a path - is_dir('') is false, so it would scan nothing.
        $this->assertSame('.', PathHelper::join('', '.'));
        $this->assertSame('.', PathHelper::join('', './'));
    }

    public function test_join_normalises_the_segment_for_an_empty_base(): void
    {
        $this->assertSame('app/Http', PathHelper::join('', './app/./Http'));
    }

    public function test_join_keeps_leading_separators_for_an_empty_base(): void
    {
        // No base means the path answers for itself; an absolute one stays absolute.
        $this->assertSame('/src', PathHelper::join('', '/src'));
        $this->assertSame('/app', PathHelper::join('', '/./app'));
        $this->assertSame('/', PathHelper::join('', '/.'));
    }

    public function test_join_answers_empty_for_an_empty_base_and_an_empty_path(): void
    {
        $this->assertSame('', PathHelper::join('', ''));
    }

    public function test_join_with_a_dot_path_relativises_to_a_clean_path(): void
    {
        $joined = PathHelper::join('/var/www/project', './app/A.php');

        $this->assertSame('app/A.php', PathHelper::relativeTo($joined, '/var/www/project'));
    }

    public function test_join_and_relative_to_are_inverses(): void
    {
        $joined = PathHelper::join('/var/www/project', 'src/File.php');

        $this->assertSame('src/File.php', PathHelper::relativeTo($joined, '/var/www/project'));
    }

    // =========================================================================
    // join() and a Windows drive or volume root - ShieldCI/analyzers-core#247
    //
    // 'C:' is the current directory on drive C, and '\\?\C:' the volume
    // device: neither is the root the base named.
    // =========================================================================

    /**
     * @return array<string, array{string, string}>
     */
    public static function windowsRoots(): array
    {
        return [
            'drive root' => ['C:\\', 'C:\\'],
            'drive root, forward slash' => ['C:/', 'C:/'],
            'lowercase drive root' => ['c:\\', 'c:\\'],
            'drive root, doubled separator' => ['C:\\\\', 'C:\\'],
            'drive root, mixed separators' => ['C:/\\', 'C:/'],
            'extended-length drive root' => ['\\\\?\\C:\\', '\\\\?\\C:\\'],
            'extended-length drive root, forward slashes' => ['//?/C:/', '//?/C:/'],
            'device drive root' => ['\\\\.\\C:\\', '\\\\.\\C:\\'],
            'extended-length drive root, separator doubled after the prefix' => ['//?//C:/', '//?//C:/'],
            'volume root' => ['\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}\\', '\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}\\'],
        ];
    }

    #[DataProvider('windowsRoots')]
    public function test_join_answers_a_windows_root_as_the_root(string $base, string $root): void
    {
        foreach (['', '.', './', '\\'] as $path) {
            $this->assertSame($root, PathHelper::join($base, $path, windows: true), "'{$path}'");
        }
    }

    #[DataProvider('windowsRoots')]
    public function test_join_keeps_every_other_answer_for_a_windows_root(string $base, string $root): void
    {
        $bare = rtrim($base, '/\\');

        $this->assertSame($bare, PathHelper::join($base, '', windows: false));
        $this->assertSame($bare, PathHelper::join($base, '.', windows: false));
        $this->assertSame($bare . '/app', PathHelper::join($base, 'app', windows: false));
        $this->assertSame($bare . '/app', PathHelper::join($base, 'app', windows: true));
        $this->assertSame($bare . '/app', PathHelper::join($root, '\\app', windows: true));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function basesThatAreNotWindowsRoots(): array
    {
        return [
            'drive-relative' => ['C:', 'C:'],
            'extended-length drive, no separator' => ['\\\\?\\C:', '\\\\?\\C:'],
            'directory on a drive' => ['C:\\proj\\', 'C:\\proj'],
            'extended-length directory' => ['\\\\?\\C:\\proj\\', '\\\\?\\C:\\proj'],
            'UNC share' => ['\\\\server\\share\\', '\\\\server\\share'],
            'extended-length UNC share' => ['\\\\?\\UNC\\server\\share\\', '\\\\?\\UNC\\server\\share'],
            'volume name with no prefix' => ['Volume{b75e2c83-0000-0000-0000-602f00000000}\\', 'Volume{b75e2c83-0000-0000-0000-602f00000000}'],
            'slash root' => ['/', '/'],
            'no drive' => ['proj/', 'proj'],
            'drive letter and newline' => ["C:\n\\", "C:\n"],
        ];
    }

    #[DataProvider('basesThatAreNotWindowsRoots')]
    public function test_join_still_trims_a_base_that_is_not_a_windows_root(string $base, string $expected): void
    {
        foreach ([true, false] as $windows) {
            $this->assertSame($expected, PathHelper::join($base, '', windows: $windows));
            $this->assertSame($expected, PathHelper::join($base, '.', windows: $windows));
        }
    }
}
