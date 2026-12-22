<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Class_;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Enums\ParseFailureCause;
use ShieldCI\AnalyzersCore\Support\AstParser;
use ShieldCI\AnalyzersCore\Support\FilamentPanelDetector;
use ShieldCI\AnalyzersCore\Support\FileParser;
use ShieldCI\AnalyzersCore\Support\PackageDetector;
use ShieldCI\AnalyzersCore\Tests\Support\CreatesTestApplication;
use ShieldCI\AnalyzersCore\Tests\Support\EvaluatesUnderOpenBasedir;
use ShieldCI\AnalyzersCore\Tests\Support\FakeRecordingParser;

class FilamentPanelDetectorTest extends TestCase
{
    use CreatesTestApplication;
    use EvaluatesUnderOpenBasedir;

    /**
     * Trips the cheap str_contains() gate on both 'extends' and 'PanelProvider', parses fine,
     * and is not a panel provider. Shared so the tests that differ only in which parser they
     * inject cannot drift apart in their fixture instead.
     */
    private const NOT_A_PANEL_PROVIDER = <<<'PHP'
        <?php

        namespace App\Providers;

        use Illuminate\Support\ServiceProvider;

        // Nothing to do with PanelProvider, despite the word appearing here.
        class AppServiceProvider extends ServiceProvider
        {
        }
        PHP;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTestApplication();
    }

    protected function tearDown(): void
    {
        $this->tearDownTestApplication();
        parent::tearDown();
    }

    public function test_is_filament_configured_returns_false_when_package_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_filament_configured_returns_false_when_no_panel_providers(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_filament_configured_detects_admin_panel_provider_in_filament_dir(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        // Create app/Providers/Filament/AdminPanelProvider.php
        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    public function panel(): Panel
    {
        return Panel::make('admin')
            ->default();
    }
}
PHP;
        file_put_contents($filamentDir.'/AdminPanelProvider.php', $providerCode);

        // Register in bootstrap/providers.php (Laravel 11)
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_filament_configured_detects_custom_panel_provider_in_providers_dir(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        // Create app/Providers/MyCustomPanelProvider.php (directly in Providers, not Filament subdir)
        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);

        $providerCode = <<<'PHP'
<?php

namespace App\Providers;

use Filament\Panel\PanelProvider;

class MyCustomPanelProvider extends PanelProvider
{
    public function panel(): Panel
    {
        return Panel::make('custom');
    }
}
PHP;
        file_put_contents($providersDir.'/MyCustomPanelProvider.php', $providerCode);

        // Register in config/app.php (Laravel 10)
        $this->registerProviderInConfigApp('App\\Providers\\MyCustomPanelProvider');

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_filament_configured_detects_panel_provider_with_fully_qualified_name(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Use fully qualified class name with leading backslash
        $providerCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

class AppPanelProvider extends \Filament\Panel\PanelProvider
{
    public function panel(): Panel
    {
        return Panel::make('app');
    }
}
PHP;
        file_put_contents($filamentDir.'/AppPanelProvider.php', $providerCode);

        // Register provider
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AppPanelProvider');

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_filament_configured_detects_panel_provider_with_use_statement(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Use statement imports PanelProvider, then just use the short name
        $providerCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;
use Filament\Panel\Panel;

class DashboardProvider extends PanelProvider
{
    public function panel(): Panel
    {
        return Panel::make('dashboard');
    }
}
PHP;
        file_put_contents($filamentDir.'/DashboardProvider.php', $providerCode);

        // Register provider
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\DashboardProvider');

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_filament_configured_returns_false_when_provider_does_not_extend_panel_provider(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Create a provider that extends ServiceProvider, not PanelProvider
        $providerCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        //
    }
}
PHP;
        file_put_contents($filamentDir.'/FilamentServiceProvider.php', $providerCode);

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_filament_configured_ignores_non_provider_files(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Create a non-provider file
        $helperCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

class FilamentHelper
{
    public static function configure(): void
    {
        // Just a helper, not a provider
    }
}
PHP;
        file_put_contents($filamentDir.'/FilamentHelper.php', $helperCode);

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_filament_configured_handles_multiple_panel_providers(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Create multiple panel providers
        $adminProvider = <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    //
}
PHP;
        file_put_contents($filamentDir.'/AdminPanelProvider.php', $adminProvider);

        $appProvider = <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AppPanelProvider extends PanelProvider
{
    //
}
PHP;
        file_put_contents($filamentDir.'/AppPanelProvider.php', $appProvider);

        // Register one of them (should be sufficient)
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_filament_configured_returns_false_when_provider_not_registered(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Create panel provider but DON'T register it
        $providerCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    //
}
PHP;
        file_put_contents($filamentDir.'/AdminPanelProvider.php', $providerCode);

        // Note: Not calling registerProviderInBootstrap or registerProviderInConfigApp

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_filament_configured_detects_registration_in_config_app(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    //
}
PHP;
        file_put_contents($filamentDir.'/AdminPanelProvider.php', $providerCode);

        // Register in config/app.php (Laravel 10 style)
        $this->registerProviderInConfigApp('App\\Providers\\Filament\\AdminPanelProvider');

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_filament_configured_skips_class_without_extends(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Create a PHP file that contains 'extends' and 'PanelProvider' as strings
        // (passes the quick string check) but the actual class has no extends clause
        // This triggers line 205: $class->extends === null
        $providerCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

// The words "extends" and "PanelProvider" appear in this comment
class StandaloneClass
{
    public function description(): string
    {
        return 'This class extends nothing and is not a PanelProvider';
    }
}
PHP;
        file_put_contents($filamentDir.'/StandaloneClass.php', $providerCode);

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_filament_configured_returns_false_when_provider_not_in_bootstrap(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Create a valid PanelProvider class
        $providerCode = <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    //
}
PHP;
        file_put_contents($filamentDir.'/AdminPanelProvider.php', $providerCode);

        // Register a DIFFERENT provider — isAnyProviderInContent() returns false (line 321)
        $bootstrapDir = $this->testDir.'/bootstrap';
        mkdir($bootstrapDir, 0755, true);
        $content = <<<'PHP'
<?php

return [
    App\Providers\AppServiceProvider::class,
];
PHP;
        file_put_contents($bootstrapDir.'/providers.php', $content);

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_filament_configured_rejects_another_class_with_the_panel_providers_short_name(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writeUnregisteredAdminPanelProvider();

        $this->writeBootstrapProviders(<<<'PHP'
<?php

return [
    App\Support\AdminPanelProvider::class,
];
PHP);

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_filament_configured_accepts_a_panel_provider_registered_through_an_import(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writeUnregisteredAdminPanelProvider();

        $this->writeBootstrapProviders(<<<'PHP'
<?php

use App\Providers\Filament\AdminPanelProvider;

return [
    AdminPanelProvider::class,
];
PHP);

        $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_filament_configured_resolves_a_name_qualified_through_an_imported_namespace(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writeUnregisteredAdminPanelProvider();

        $this->writeBootstrapProviders(<<<'PHP'
<?php use App\Providers\Filament; return [Filament\AdminPanelProvider::class];
PHP);

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_is_filament_configured_reads_a_group_import_with_a_comment_inside(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writeUnregisteredAdminPanelProvider();

        $this->writeBootstrapProviders(<<<'PHP'
<?php use App\Providers\{
    // panels
    Filament\AdminPanelProvider,
}; return [AdminPanelProvider::class];
PHP);

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_is_filament_configured_rejects_another_class_with_a_global_panel_providers_name(): void
    {
        $this->createComposerLock(['filament/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);
        file_put_contents(
            $filamentDir.'/AdminPanelProvider.php',
            '<?php class AdminPanelProvider extends \Filament\Panel\PanelProvider {}'
        );

        $this->writeBootstrapProviders('<?php return [App\Support\AdminPanelProvider::class];');

        $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    #[DataProvider('panelProvidersWithAnAwkwardNamespace')]
    public function test_is_filament_configured_qualifies_the_panel_provider_with_its_real_namespace(string $providerSource): void
    {
        $this->createComposerLock(['filament/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);
        file_put_contents($filamentDir.'/AdminPanelProvider.php', $providerSource);

        $this->writeBootstrapProviders('<?php return [ App\Providers\Filament\AdminPanelProvider::class, ];');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function panelProvidersWithAnAwkwardNamespace(): array
    {
        return [
            'braced namespace' => [<<<'PHP'
<?php namespace App\Providers\Filament { use Filament\PanelProvider; class AdminPanelProvider extends PanelProvider {} }
PHP],
            'declaration-shaped comment first' => [<<<'PHP'
<?php // Generated: namespace Legacy;
namespace App\Providers\Filament; use Filament\PanelProvider; class AdminPanelProvider extends PanelProvider {}
PHP],
            'braced namespace that does not parse' => [<<<'PHP'
<?php namespace App\Providers\Filament { use Filament\PanelProvider; class AdminPanelProvider extends PanelProvider { public function panel( } }
PHP],
            'declaration-shaped comment first, does not parse' => [<<<'PHP'
<?php // Generated: namespace Legacy;
namespace App\Providers\Filament; use Filament\PanelProvider; class AdminPanelProvider extends PanelProvider { public function panel( }
PHP],
            'second of two namespaces' => [<<<'PHP'
<?php
namespace App\Support;
class Helper {}
namespace App\Providers\Filament;
use Filament\PanelProvider;
class AdminPanelProvider extends PanelProvider {}

PHP],
            'second of two braced namespaces' => [<<<'PHP'
<?php namespace App\Support { class Helper {} } namespace App\Providers\Filament { use Filament\PanelProvider; class AdminPanelProvider extends PanelProvider {} }
PHP],
            'second of two braced namespaces, does not parse' => [<<<'PHP'
<?php namespace App\Support { class Helper {} } namespace App\Providers\Filament { use Filament\PanelProvider; class AdminPanelProvider extends PanelProvider { public function panel( } }
PHP],
        ];
    }

    public function test_is_filament_configured_reads_a_quoted_registration_after_an_apostrophe_in_a_comment(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writeUnregisteredAdminPanelProvider();

        $b = chr(92).chr(92);
        mkdir($this->testDir.'/config', 0755, true);
        file_put_contents($this->testDir.'/config/app.php', <<<PHP
<?php

use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

return [

    /*
    | This value is the name of your application. This value is used when the
    | framework needs to place the application's name in a notification or
    | any other location as required by the application or its packages.
    */

    'name' => env('APP_NAME', 'Laravel'),

    'providers' => ServiceProvider::defaultProviders()->merge([
        'App{$b}Providers{$b}Filament{$b}AdminPanelProvider',
    ])->toArray(),

];
PHP);

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_is_filament_configured_ignores_a_commented_out_panel_provider(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writeUnregisteredAdminPanelProvider();
        $this->writeBootstrapProviders(<<<'PHP'
<?php

return [
    App\Providers\AppServiceProvider::class,
    // App\Providers\Filament\AdminPanelProvider::class,
];
PHP);

        $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_is_filament_configured_accepts_a_panel_provider_registered_beside_a_comment(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writeUnregisteredAdminPanelProvider();
        $this->writeBootstrapProviders(<<<'PHP'
<?php

return [
    // App\Providers\AppServiceProvider::class,
    App\Providers\Filament\AdminPanelProvider::class, // admin
];
PHP);

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    private function writeUnregisteredAdminPanelProvider(): void
    {
        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);
        file_put_contents($filamentDir.'/AdminPanelProvider.php', <<<'PHP'
<?php

namespace App\Providers\Filament;

class AdminPanelProvider extends \Filament\Panel\PanelProvider
{
}
PHP);
    }

    private function writeBootstrapProviders(string $content): void
    {
        mkdir($this->testDir.'/bootstrap', 0755, true);
        file_put_contents($this->testDir.'/bootstrap/providers.php', $content);
    }

    public function test_get_panel_provider_handles_unreadable_file(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        // Create a provider file with correct content but make it unreadable (line 189)
        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, "<?php\nnamespace App\\Providers\\Filament;\nuse Filament\\Panel\\PanelProvider;\nclass AdminPanelProvider extends PanelProvider {}");
        chmod($providerFile, 0000);

        // Suppress expected PHP warning from file_get_contents on unreadable file
        $previousHandler = set_error_handler(fn () => true);

        try {
            $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($result);

        // Restore permissions for cleanup
        chmod($providerFile, 0644);
    }

    /**
     * A panel provider that will not parse makes isConfigured() answer false, which
     * is the same answer it gives for an application that never configured Filament. The
     * injected parser is what separates the two.
     *
     * The fixture has to contain both 'extends' and 'PanelProvider' as literal strings: a
     * cheap str_contains() gate rejects the file before any parsing otherwise, and a broken
     * file that fails that gate is never seen by the parser at all. Failure visibility here
     * is therefore partial by design -- do not read failures() as exhaustive for this method.
     *
     * The verdict below does not turn on the parse. A provider that does not parse still has
     * its class name recovered from the source; this one is unconfigured because nothing
     * registers it, and the recovery is recorded all the same.
     */
    public function test_is_filament_configured_records_a_broken_provider_on_an_injected_parser(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    public function panel(
}
PHP);

        $parser = new AstParser();

        // False because nothing registers it, not because it would not parse: the class name is
        // recovered from the source either way. Register it and this is true -- see
        // test_recovers_a_registered_panel_provider_that_does_not_parse().
        $this->assertFalse((new FilamentPanelDetector($parser))->isConfigured($this->testDir));

        $this->assertTrue($parser->hasFailure($providerFile));
        $this->assertSame(ParseFailureCause::SyntaxError, $parser->failures()[0]->cause);
        $this->assertSame([$providerFile], $parser->recoveries());
    }

    /**
     * A provider that parses leaves the injected parser's log empty, so the parameter does
     * not turn every healthy application into a reported failure.
     */
    public function test_an_injected_parser_records_nothing_for_a_provider_that_parses(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        file_put_contents($filamentDir.'/AdminPanelProvider.php', <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
}
PHP);

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();

        // Asserting the verdict, not just the empty log. True is only reachable by parsing the
        // file and resolving its class name, so it is evidence the parser was actually used;
        // an empty failure log on its own is also what a detector that never opened the file
        // would produce, which is the opposite of what this test is for.
        $this->assertTrue((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertSame([], $parser->failures());
    }

    /**
     * AstParser records rather than throws, so the regex fallback in panelProviderClassName()
     * is unreachable through it -- which is why it carried a coverage-ignore until the
     * parameter became an interface. A consumer's own RecordingParserInterface may throw, and
     * then the fallback is the difference between "we could not read it" and telling an
     * application that plainly has Filament that it does not.
     */
    public function test_falls_back_to_a_regex_when_the_injected_parser_throws(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        file_put_contents($filamentDir.'/AdminPanelProvider.php', <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
}
PHP);

        $this->registerProviderInBootstrap('App\Providers\Filament\AdminPanelProvider');

        $parser = new FakeRecordingParser(new \RuntimeException('parser exploded'));

        $this->assertTrue((new FilamentPanelDetector($parser))->isConfigured($this->testDir));

        // The limit of the docblock's promise that the parser says how the answer was reached,
        // asserted rather than left to be discovered. A parser that throws never recorded a
        // failure, and recordRecovery() is defined as a no-op without one, so this verdict comes
        // out of a regex and says so nowhere. RecordingParserInterface has no recordFailure()
        // for the detector to call, so closing this means widening that contract.
        $this->assertSame([], $parser->failures());
        $this->assertSame([], $parser->recoveries());
    }

    /**
     * Bookkeeping is a courtesy and must not cost the caller its verdict. recordRecovery() is
     * the one parser call the detector makes after it already knows the answer, so a consumer
     * implementation that throws there -- a container-backed log, a full disk -- has to lose the
     * log entry, not turn isConfigured() into an exception the caller never asked to handle.
     */
    public function test_survives_a_parser_that_throws_when_recording_a_recovery(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
}
PHP);

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        // Parses fine and is on the failure log, so the AST path reaches recordRecovery().
        $rebuilt = (new AstParser())->parseCode("<?php\nclass AdminPanelProvider extends PanelProvider {}\n");

        $parser = new FakeRecordingParser(
            null,
            $rebuilt,
            [$providerFile],
            new \RuntimeException('record exploded'),
        );

        $this->assertTrue((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
    }

    /**
     * A commented-out provider is not a provider. The regex runs on a file nobody can parse --
     * that is the whole premise -- so it is the one match in the package with no syntax tree
     * behind it to tell a live declaration from a dead one. Left on raw source it reports a
     * class that does not exist, and the caller cannot tell that verdict from a real one.
     */
    public function test_the_fallback_ignores_a_provider_that_only_appears_in_a_comment(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AppServiceProvider.php';
        file_put_contents($providerFile, <<<'PHP'
<?php

namespace App\Providers\Filament;

use Illuminate\Support\ServiceProvider;

// class AdminPanelProvider extends PanelProvider (removed in v3)
class AppServiceProvider extends ServiceProvider
{
    public function register(
}
PHP);

        // Still listed, which is what makes the false positive reachable end to end: recover a
        // class name from the comment and it matches a registration that means nothing.
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();

        $this->assertFalse((new FilamentPanelDetector($parser))->isConfigured($this->testDir));

        // The file genuinely would not parse, so the failure record stands. Nothing was
        // recovered from it, and the log has to keep those two apart.
        $this->assertTrue($parser->hasFailure($providerFile));
        $this->assertSame([], $parser->recoveries());
    }

    /**
     * The same hole one step along: a provider declaration inside a string literal -- a code
     * generator's template, a fixture, a docblock example lifted into a heredoc -- reads to a
     * regex exactly like the real thing.
     */
    public function test_the_fallback_ignores_a_provider_inside_a_string_literal(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/PanelStubs.php';
        file_put_contents($providerFile, <<<'PHP'
<?php

namespace App\Providers\Filament;

use Illuminate\Support\ServiceProvider;

class PanelStubs extends ServiceProvider
{
    public const STUB = 'class AdminPanelProvider extends PanelProvider {}';

    public function register(
}
PHP);

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();

        $this->assertFalse((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertSame([], $parser->recoveries());
    }

    /**
     * The fallback is not a rubber stamp: a file that trips the cheap string gate but does not
     * actually extend PanelProvider must still come back as not-a-panel-provider.
     */
    public function test_the_fallback_rejects_a_file_that_does_not_extend_panel_provider(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);

        file_put_contents($providersDir.'/AppServiceProvider.php', self::NOT_A_PANEL_PROVIDER);

        $detector = new FilamentPanelDetector(new FakeRecordingParser(new \RuntimeException('parser exploded')));

        $this->assertFalse($detector->isConfigured($this->testDir));
    }

    /**
     * An anonymous class extending PanelProvider satisfies the "does it extend" regex but has
     * no name to report, so the fallback has to give up rather than invent one.
     */
    public function test_the_fallback_gives_up_when_the_class_has_no_name(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);

        file_put_contents($providersDir.'/panels.php', <<<'PHP'
<?php

namespace App\Providers;

use Filament\Panel\PanelProvider;

return new class extends PanelProvider
{
};
PHP);

        $detector = new FilamentPanelDetector(new FakeRecordingParser(new \RuntimeException('parser exploded')));

        $this->assertFalse($detector->isConfigured($this->testDir));
    }

    /**
     * The detector asks for a contract, not for AstParser. A double that is plainly not an
     * AstParser must still drive it -- this is what the RecordingParserInterface parameter is
     * worth to a consumer holding its own parser.
     */
    public function test_drives_any_recording_parser_not_just_ast_parser(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, "<?php\n\nclass AdminPanelProvider extends PanelProvider\n{\n}\n");

        $parser = new FakeRecordingParser();

        $this->assertFalse((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertSame([$providerFile], $parser->parsedPaths);
    }


    /**
     * A provider in the global namespace. Unusual, but the join has to cope: there is no
     * namespace to prefix, so the bare class name is the fully qualified name, and prefixing
     * anything would produce a class that does not exist.
     */
    public function test_detects_a_panel_provider_that_declares_no_namespace(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);

        file_put_contents($providersDir.'/AdminPanelProvider.php', <<<'PHP'
<?php

class AdminPanelProvider extends PanelProvider
{
}
PHP);

        $this->registerProviderInBootstrap('AdminPanelProvider');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * The bug behind #76, stated as behaviour: an application that has Filament, has written a
     * panel provider, and has registered it is configured -- and stays configured when that
     * provider stops parsing. Reporting false here is the same answer given for an application
     * that never had Filament, so every check gated on it is skipped on a panel that may be
     * unprotected.
     *
     * The verdict is recovered, not the file. The failure record stands, and recoveries() says
     * the class name came from a regex rather than an AST, so a reporter can tell the two apart.
     */
    public function test_recovers_a_registered_panel_provider_that_does_not_parse(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    public function panel(
}
PHP);

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();

        $this->assertTrue((new FilamentPanelDetector($parser))->isConfigured($this->testDir));

        $this->assertTrue($parser->hasFailure($providerFile));
        $this->assertSame([$providerFile], $parser->recoveries());
        $this->assertSame([$providerFile], array_column($parser->failures(), 'path'));
    }

    /**
     * #78: a second run on a shared parser. The orchestrator resets the failure log between
     * runs but need not drain the AST cache, and the fallback is gated on hasFailure() -- so
     * a cached empty AST from the first run would silently switch recovery off in the second.
     */
    public function test_recovers_a_broken_panel_provider_again_after_the_failure_log_is_reset(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    public function panel(
}
PHP);

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();
        $detector = new FilamentPanelDetector($parser);

        $this->assertTrue($detector->isConfigured($this->testDir));

        $parser->resetFailures();

        $this->assertTrue($detector->isConfigured($this->testDir));
        $this->assertTrue($parser->hasFailure($providerFile));
        $this->assertSame([$providerFile], $parser->recoveries());
    }

    /**
     * The fallback is gated on a recorded failure, not on an empty AST. A file that parses
     * cleanly and simply is not a panel provider must not reach the regex: "no panel provider
     * here" is a real answer and the AST is the authority on it. Gate on the AST instead and
     * the reasoning inverts into #76 itself -- a file whose statements are legitimately absent
     * gets read as one the parser could not read.
     */
    public function test_does_not_run_the_fallback_over_a_file_that_parsed(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);

        file_put_contents($providersDir.'/AppServiceProvider.php', self::NOT_A_PANEL_PROVIDER);

        $parser = new AstParser();

        $this->assertFalse((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertSame([], $parser->failures());
        $this->assertSame([], $parser->recoveries());
    }

    /**
     * The recovery names the class that extends PanelProvider, not merely the first class in the
     * file that extends anything. Both live here, the wrong one first, and only the anchored
     * match tells them apart.
     */
    public function test_the_fallback_names_the_class_that_actually_extends_panel_provider(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);

        $providerFile = $providersDir.'/Panels.php';
        file_put_contents($providerFile, <<<'PHP'
<?php

namespace App\Providers;

use Filament\Panel\PanelProvider;
use Illuminate\Support\ServiceProvider;

class SupportServiceProvider extends ServiceProvider
{
}

class AdminPanelProvider extends PanelProvider
{
    public function panel(
}
PHP);

        $this->registerProviderInBootstrap('App\\Providers\\AdminPanelProvider');

        $parser = new AstParser();

        $this->assertTrue((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertSame([$providerFile], $parser->recoveries());
    }

    /**
     * Filament's base class is Filament\PanelProvider, and a provider may reach it through an
     * alias or spell it fully qualified. Each is the name PHP resolves, not the name as written,
     * so a provider that does either is still a panel provider -- in a file that parses and in
     * one the regex has to read.
     */
    #[DataProvider('panelProviderBases')]
    public function test_recognises_the_panel_provider_base_by_the_name_it_resolves_to(string $imports, string $extends, bool $isPanelProvider): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, "<?php\n\nnamespace App\\Providers\\Filament;\n\n{$imports}\n\nclass AdminPanelProvider extends {$extends}\n{\n}\n");

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();

        $this->assertSame($isPanelProvider, (new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertFalse($parser->hasFailure($providerFile));
    }

    /**
     * The same names read by the regex fallback, off a file that does not parse. The import is
     * read by the lexer, which needs no parse either, and a commented-out import is no import.
     */
    #[DataProvider('panelProviderBases')]
    #[DataProvider('panelProviderBasesOnlyTheFallbackCanMisread')]
    public function test_the_fallback_recognises_the_panel_provider_base_by_the_name_it_resolves_to(string $imports, string $extends, bool $isPanelProvider): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, "<?php\n\nnamespace App\\Providers\\Filament;\n\n{$imports}\n\nclass AdminPanelProvider extends {$extends}\n{\n    public function panel(\n}\n");

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();

        $this->assertSame($isPanelProvider, (new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertTrue($parser->hasFailure($providerFile));
        $this->assertSame($isPanelProvider ? [$providerFile] : [], $parser->recoveries());
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function panelProviderBases(): array
    {
        return [
            'Filament\PanelProvider under an alias' => ['use Filament\PanelProvider as BasePanel;', 'BasePanel', true],
            'Filament\Panel\PanelProvider under an alias' => ['use Filament\Panel\PanelProvider as BasePanel;', 'BasePanel', true],
            'Filament\PanelProvider fully qualified' => ['', '\Filament\PanelProvider', true],
            'Filament\Panel\PanelProvider fully qualified' => ['', '\Filament\Panel\PanelProvider', true],
            'an alias in another case' => ['use filament\panelprovider as BasePanel;', 'basepanel', true],
            'a fully qualified name in another case' => ['', '\FILAMENT\PANELPROVIDER', true],
            'Filament\PanelProvider qualified through an imported namespace' => ['use Filament as F;', 'F\PanelProvider', true],
            'Filament\PanelProvider imported under its own name' => ['use Filament\PanelProvider;', 'PanelProvider', true],
            'PanelProvider with no import at all' => ['', 'PanelProvider', true],
            'an alias for another class' => ['use Illuminate\Support\ServiceProvider as BasePanel;', 'BasePanel', false],
            'another class called PanelProvider, fully qualified' => ['', '\Other\PanelProvider', false],
            'a qualified name through an alias for another namespace' => ['use Acme\Panels as Filament;', 'Filament\PanelProvider', false],
            'Filament\Panel\PanelProvider written relative, as this always read it' => ['', 'Filament\Panel\PanelProvider', true],
            'Filament\PanelProvider written relative to the namespace' => ['', 'Filament\PanelProvider', false],
            'Filament\PanelProvider written relative through namespace\\' => ['', 'namespace\Filament\PanelProvider', false],
            // A name written as Filament's always was counts only where nothing redirected it (#350)
            'Filament\Panel\PanelProvider imported under its own name' => ['use Filament\Panel\PanelProvider;', 'PanelProvider', true],
            'PanelProvider with no import, in another case' => ['', 'PANELPROVIDER', true],
            'another class called PanelProvider, imported' => ['use Acme\PanelProvider;', 'PanelProvider', false],
            'another class called PanelProvider, imported and written in another case' => ['use Acme\PanelProvider;', 'panelprovider', false],
            'a global PanelProvider, fully qualified' => ['', '\PanelProvider', false],
            'Filament\Panel\PanelProvider through an alias for another namespace' => ['use Acme as Filament;', 'Filament\Panel\PanelProvider', false],
            'Filament\Panel\PanelProvider through an alias in another case' => ['use Acme as FILAMENT;', 'Filament\Panel\PanelProvider', false],
        ];
    }

    /**
     * A file with no namespace resolves a name to itself, so a bare or fully qualified
     * PanelProvider there is the name as written, never redirected -- parsed or recovered.
     */
    #[DataProvider('legacyBasesInTheGlobalNamespace')]
    public function test_a_legacy_base_in_a_file_with_no_namespace_is_still_found(string $extends, bool $broken): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        $body = $broken ? "{\n    public function panel(\n}\n" : "{\n}\n";
        file_put_contents($providerFile, "<?php\n\nclass AdminPanelProvider extends {$extends}\n{$body}");

        $this->registerProviderInBootstrap('AdminPanelProvider');

        $parser = new AstParser();

        $this->assertTrue((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertSame($broken, $parser->hasFailure($providerFile));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function legacyBasesInTheGlobalNamespace(): array
    {
        return [
            'PanelProvider, parsed' => ['PanelProvider', false],
            '\PanelProvider, parsed' => ['\PanelProvider', false],
            'Filament\Panel\PanelProvider, parsed' => ['Filament\Panel\PanelProvider', false],
            'PanelProvider, recovered' => ['PanelProvider', true],
            '\PanelProvider, recovered' => ['\PanelProvider', true],
            'Filament\Panel\PanelProvider, recovered' => ['Filament\Panel\PanelProvider', true],
        ];
    }

    /**
     * A parser that resolves the base but names no namespace for its class leaves no way to tell
     * whether an import redirected a legacy spelling, so the name as written is judged as it
     * always was -- the same as for a parser that resolves nothing.
     */
    public function test_a_legacy_base_whose_class_has_no_namespace_on_record_is_judged_as_written(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        file_put_contents($filamentDir.'/AdminPanelProvider.php', "<?php\n\nnamespace App\\Providers\\Filament;\n\nclass AdminPanelProvider extends PanelProvider\n{\n}\n");

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        // Resolved, but never through a name resolver, so the class has no namespacedName
        $ast = (new AstParser())->parseCode("<?php\nclass AdminPanelProvider extends PanelProvider {}\n");
        $this->assertInstanceOf(Class_::class, $ast[0]);
        $this->assertNotNull($ast[0]->extends);
        $ast[0]->extends->setAttribute('resolvedName', new FullyQualified('Acme\\PanelProvider'));

        $this->assertTrue((new FilamentPanelDetector(new FakeRecordingParser(null, $ast)))->isConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function panelProviderBasesOnlyTheFallbackCanMisread(): array
    {
        return [
            'a commented-out alias' => ['// use Filament\PanelProvider as BasePanel;', 'BasePanel', false],
            'an alias imported inside a string' => ["\$stub = 'use Filament\\PanelProvider as BasePanel;';", 'BasePanel', false],
        ];
    }

    /**
     * PHP class names ignore case, and so does the cheap string gate in front of the parse: a
     * provider whose own name does not repeat the word, and whose base is spelled in another
     * case, is still a panel provider -- parsed or recovered.
     */
    #[DataProvider('panelProviderBasesInAnotherCase')]
    public function test_a_provider_whose_only_mention_of_the_base_is_in_another_case_is_found(string $imports, string $extends, bool $broken): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $body = $broken ? "{\n    public function panel(\n}\n" : "{\n}\n";
        file_put_contents($filamentDir.'/Admin.php', "<?php\n\nnamespace App\\Providers\\Filament;\n\n{$imports}\n\nclass Admin extends {$extends}\n{$body}");

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\Admin');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function panelProviderBasesInAnotherCase(): array
    {
        return [
            'an alias, parsed' => ['use filament\panelprovider as Base;', 'Base', false],
            'a fully qualified name, parsed' => ['', '\FILAMENT\PANELPROVIDER', false],
            'an alias, recovered' => ['use filament\panelprovider as Base;', 'Base', true],
            'a fully qualified name, recovered' => ['', '\FILAMENT\PANELPROVIDER', true],
        ];
    }

    /**
     * In a file of several namespaces, the recovery reads a class's base against the namespace
     * and the imports that enclose that class, as PHP does -- not against the file's first
     * namespace, nor against every namespace's imports merged.
     */
    #[DataProvider('panelProvidersAmongSeveralNamespaces')]
    public function test_the_fallback_resolves_the_base_in_the_namespace_that_declares_the_class(string $source, string $registered, bool $isPanelProvider): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, $source."\n{\n    public function panel(\n}\n");

        $this->registerProviderInBootstrap($registered);

        $parser = new AstParser();

        $this->assertSame($isPanelProvider, (new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertTrue($parser->hasFailure($providerFile));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function panelProvidersAmongSeveralNamespaces(): array
    {
        return [
            'an alias an earlier namespace imports' => [
                "<?php\nnamespace Legacy;\nuse Filament\PanelProvider as Base;\nnamespace App\Providers\Filament;\nuse Illuminate\Support\ServiceProvider as Base;\nclass AdminPanelProvider extends Base",
                'App\Providers\Filament\AdminPanelProvider',
                false,
            ],
            'an alias the enclosing namespace imports after another one' => [
                "<?php\nnamespace Legacy;\nuse Illuminate\Support\ServiceProvider as Base;\nnamespace App\Providers\Filament;\nuse Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base",
                'App\Providers\Filament\AdminPanelProvider',
                true,
            ],
            'a relative name read against an earlier namespace' => [
                "<?php\nnamespace Filament;\nclass Dummy {}\nnamespace App\Providers\Filament;\nclass AdminPanelProvider extends Panel\PanelProvider",
                'App\Providers\Filament\AdminPanelProvider',
                false,
            ],
            'a relative name read against its own namespace' => [
                "<?php\nnamespace App\Providers\Filament;\nclass Dummy {}\nnamespace Filament;\nclass AdminPanelProvider extends Panel\PanelProvider",
                'Filament\AdminPanelProvider',
                true,
            ],
            'a namespace named by a reserved word' => [
                "<?php\nnamespace Legacy;\nuse Filament\PanelProvider as Base;\nnamespace Match;\nuse Illuminate\Support\ServiceProvider as Base;\nclass AdminPanelProvider extends Base",
                'Match\AdminPanelProvider',
                false,
            ],
            'the namespace keyword used as a constant name' => [
                "<?php\nnamespace App\Providers\Filament;\nuse Filament\PanelProvider as Base;\n\$x = Foo::NAMESPACE and 1;\nclass AdminPanelProvider extends Base",
                'App\Providers\Filament\AdminPanelProvider',
                true,
            ],
            'Filament\PanelProvider written in the global namespace' => [
                "<?php\nclass AdminPanelProvider extends Filament\PanelProvider",
                'AdminPanelProvider',
                true,
            ],
            'a namespace declaration left without its semicolon' => [
                "<?php\nnamespace App\Providers\Filament\nclass AdminPanelProvider extends PanelProvider",
                // A declaration the lexer cannot read whole names no namespace, as it never has
                'AdminPanelProvider',
                true,
            ],
            'a namespace declaration ended by a close tag before HTML' => [
                "<?php\nnamespace App\Providers\Filament ?>\n<p>x</p>\n<?php\nclass AdminPanelProvider extends PanelProvider",
                'App\Providers\Filament\AdminPanelProvider',
                true,
            ],
            'a namespace declaration ended by a close tag before another open tag' => [
                "<?php namespace App\Providers\Filament ?><?php class AdminPanelProvider extends PanelProvider",
                'App\Providers\Filament\AdminPanelProvider',
                true,
            ],
            'a namespace declaration ended by a close tag before HTML with a quote' => [
                "<?php\nnamespace App\Providers\Filament ?>\n<p>Don't panic</p>\n<?php use Filament\PanelProvider as Z; class AdminPanelProvider extends Z",
                'App\Providers\Filament\AdminPanelProvider',
                true,
            ],
            'braced namespaces' => [
                "<?php\nnamespace Legacy {\nuse Filament\PanelProvider as Base;\n}\nnamespace App\Providers\Filament {\nuse Illuminate\Support\ServiceProvider as Base;\nclass AdminPanelProvider extends Base",
                'App\Providers\Filament\AdminPanelProvider',
                false,
            ],
        ];
    }

    /**
     * An import applies to the code after it, not to a class declared before it, and a trait's
     * `use` inside a class body is no import at all. The recovery reads a class's base against
     * the imports above it alone.
     */
    #[DataProvider('importsAroundTheProvider')]
    public function test_the_fallback_reads_a_base_against_the_imports_before_its_class(string $source, bool $isPanelProvider): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, "<?php\nnamespace App\\Providers\\Filament;\n".$source);

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();

        $this->assertSame($isPanelProvider, (new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertTrue($parser->hasFailure($providerFile));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function importsAroundTheProvider(): array
    {
        $broken = "\n{\n    public function panel(\n}\n";

        return [
            'an alias imported after the class' => ["class AdminPanelProvider extends Base{$broken}use Filament\PanelProvider as Base;\n", false],
            'an alias imported after the class behind a label' => ["class AdminPanelProvider extends Base{$broken}foo: use Filament\PanelProvider as Base;\n", false],
            'an alias imported before the class behind a label' => ["foo: use Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base{$broken}", true],
            'an import left without its semicolon' => ["use Filament\PanelProvider\nclass AdminPanelProvider extends PanelProvider{$broken}", true],
            'an import ended by a close tag before HTML with a quote' => ["use Filament\PanelProvider ?>\n<p>Don't panic</p>\n<?php\nclass AdminPanelProvider extends PanelProvider{$broken}", true],
            'an import ended by a close tag before HTML opening a comment' => ["use Foo\Bar ?>\n<p>/* x</p>\n<?php\nclass AdminPanelProvider extends PanelProvider{$broken}", true],
            'a declaration in HTML after an import ended by a close tag' => ["use Foo\Bar ?>\n<p>class AdminPanelProvider extends PanelProvider</p>\n<?php function x( }\n", false],
            'an alias imported by a statement ended by a close tag' => ["use Filament\PanelProvider as B ?>\n<p>x</p>\n<?php\nclass AdminPanelProvider extends B{$broken}", true],
            'an alias imported before the class' => ["use Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base{$broken}", true],
            'an alias imported between two classes' => ["class Helper extends Base {}\nuse Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base{$broken}", true],
            "a trait's use in an earlier class" => ["class Helper { use Filament\Panel; }\nclass AdminPanelProvider extends Panel\PanelProvider{$broken}", false],
            "a closure's use before the import" => ["\$f = function () use (\$x) {};\nuse Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base{$broken}", true],
            // Which brace is stray is anyone's guess, so a use with an unmatched } after it in
            // its namespace may sit inside a class, and is not read as an import (#351)
            "a trait's use followed by a stray closing brace" => ["class H {\n public function a() { } }\n use Filament;\n}\nclass AdminPanelProvider extends Filament\PanelProvider{$broken}", false],
            "a trait's use of a namespace followed by a stray closing brace" => ["class H {\n public function a() { } }\n use Filament\Panel;\n}\nclass AdminPanelProvider extends Panel\PanelProvider{$broken}", false],
            "a trait's use left without its semicolon before a stray closing brace" => ["class H {\n public function a() { } }\n use Filament\n}\nclass AdminPanelProvider extends Filament\PanelProvider{$broken}", false],
            "a trait's use before another left without its semicolon before a stray closing brace" => ["class H {\n public function a() { } }\n use Filament\Panel;\n use Foo\n}\nclass AdminPanelProvider extends Panel\PanelProvider{$broken}", false],
            'an import with nothing stray after it' => ["use Filament\PanelProvider;\nclass AdminPanelProvider extends PanelProvider{$broken}", true],
            'an import after a stray closing brace' => ["class H { function a() {} } }\nuse Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base{$broken}", true],
            'an import under its own name after a stray closing brace' => ["class H { function a() {} } }\nuse Filament\PanelProvider;\nclass AdminPanelProvider extends PanelProvider{$broken}", true],
            'a group import' => ["use Filament\{PanelProvider as Base};\nclass AdminPanelProvider extends Base{$broken}", true],
            'an import after a stray brace in an earlier namespace' => ["}\nnamespace App\Providers\Filament;\nuse Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base{$broken}", true],
            'an import before a stray brace in a later namespace' => ["use Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base{$broken}namespace Other;\n}\n", true],
            // A spare } after a declaration leaves the imports above the declaration standing:
            // a trait's use could not have sat there
            'an alias import before a spare brace at the end of the file' => ["use Filament\PanelProvider as Base;\nclass AdminPanelProvider extends Base\n{\n    public function panel() { }\n}\n}\n", true],
            'an import of another PanelProvider before a spare brace at the end of the file' => ["use Acme\PanelProvider;\nclass AdminPanelProvider extends PanelProvider\n{\n    public function panel() { }\n}\n}\n", false],
            'an import of a namespace before a spare brace at the end of the file' => ["use Filament;\nclass AdminPanelProvider extends Filament\PanelProvider\n{\n    public function panel() { }\n}\n}\n", true],
            'an import before an interface and a stray brace' => ["use Filament\PanelProvider as Base;\ninterface I {}\n}\nclass AdminPanelProvider extends Base{$broken}", true],
            "a trait's use before an anonymous class, a ::class and a stray brace" => ["class H {\n public function a() { } }\n use Filament;\n \$x = new class {};\n \$y = Foo::class;\n}\nclass AdminPanelProvider extends Filament\PanelProvider{$broken}", false],
        ];
    }

    /**
     * A braced namespace's closing brace closes its own opening one, so it is no stray brace and
     * the imports inside the namespace stand -- for a file that does not parse, and for one
     * that does read by a parser that throws.
     */
    #[DataProvider('providersInBracedNamespaces')]
    public function test_the_fallback_reads_the_imports_of_a_braced_namespace(string $source, string $registered, bool $isPanelProvider): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, $source);

        $this->registerProviderInBootstrap($registered);

        $parser = new AstParser();

        $this->assertSame($isPanelProvider, (new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertTrue($parser->hasFailure($providerFile));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function providersInBracedNamespaces(): array
    {
        $registered = 'App\Providers\Filament\AdminPanelProvider';

        return [
            'an alias import' => ['<?php namespace App\Providers\Filament { use Filament\PanelProvider as Base; class AdminPanelProvider extends Base { public function panel( } }', $registered, true],
            'an import of another PanelProvider' => ['<?php namespace App\Providers\Filament { use Acme\PanelProvider; class AdminPanelProvider extends PanelProvider { public function panel( } }', $registered, false],
            'an alias for another namespace' => ['<?php namespace App\Providers\Filament { use Acme as Filament; class AdminPanelProvider extends Filament\Panel\PanelProvider { public function panel( } }', $registered, false],
            'an import of a namespace' => ['<?php namespace App\Providers\Filament { use Filament; class AdminPanelProvider extends Filament\PanelProvider { public function panel( } }', $registered, true],
            'two braced namespaces' => ['<?php namespace Legacy { class Dummy {} } namespace App\Providers\Filament { use Filament\PanelProvider as Base; class AdminPanelProvider extends Base { public function panel( } }', $registered, true],
            'two braced namespaces apart across a close tag' => ["<?php namespace Legacy { class Dummy {} } ?>\n<?php namespace App\\Providers\\Filament { use Filament\\PanelProvider as Base; class AdminPanelProvider extends Base { public function panel( } } ?>\n", $registered, true],
            'the global namespace' => ['<?php namespace { use Filament\PanelProvider as Base; class AdminPanelProvider extends Base { public function panel( } }', 'AdminPanelProvider', true],
            "a trait's use after the namespace's brace" => ["<?php namespace App\\Providers\\Filament { class H { function a() { } } } use Filament;\n}\nclass AdminPanelProvider extends Filament\\PanelProvider { public function panel( }", $registered, false],
        ];
    }

    public function test_a_throwing_parser_still_reads_the_imports_of_a_braced_namespace(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        file_put_contents($filamentDir.'/AdminPanelProvider.php', '<?php namespace App\Providers\Filament { use Filament\PanelProvider as Base; class AdminPanelProvider extends Base { public function panel() {} } }');

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $this->assertTrue((new FilamentPanelDetector(new FakeRecordingParser(new \RuntimeException('x'))))->isConfigured($this->testDir));
    }

    /**
     * A trait's use followed by a stray `}` is no import however the code between them reads:
     * a member named after a class-like keyword declares nothing, and a `}` with code after it
     * did not close a braced namespace, since PHP allows nothing after that but another one.
     * Read by the recovery after a parse that fails and after a parser that throws.
     */
    #[DataProvider('traitUsesBeforeAStrayBrace')]
    public function test_the_fallback_reads_no_import_out_of_a_traits_use_before_a_stray_brace(string $source): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, $source);

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $parser = new AstParser();

        $this->assertFalse((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertTrue($parser->hasFailure($providerFile));
        $this->assertFalse((new FilamentPanelDetector(new FakeRecordingParser(new \RuntimeException('x'))))->isConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function traitUsesBeforeAStrayBrace(): array
    {
        $trait = static fn (string $between): string => "<?php\nnamespace App\\Providers\\Filament;\nclass H { public function a() { } } use Filament; {$between} } class AdminPanelProvider extends Filament\\PanelProvider { public function panel( }";

        return [
            'a method named interface' => [$trait('public function interface() {}')],
            'a method named class' => [$trait('public function class() {}')],
            'a constant named trait' => [$trait('const TRAIT = 1;')],
            'an attribute argument named class' => [$trait('#[A(class: 1)] public function b() {}')],
            'a braced namespace' => ["<?php namespace App\\Providers\\Filament { class H { public function a() { } } use Filament; } class AdminPanelProvider extends Filament\\PanelProvider { public function panel( } }"],
            'a braced namespace, then a declare' => ["<?php namespace App\\Providers\\Filament { class H { public function a() { } } use Filament; } declare(ticks=1);\nclass AdminPanelProvider extends Filament\\PanelProvider { public function panel( }"],
            'a braced namespace, then a close and an open tag' => ["<?php namespace App\\Providers\\Filament { class H { public function a() { } } use Filament; } ?>\n<?php class AdminPanelProvider extends Filament\\PanelProvider { public function panel( }"],
            'a braced namespace, then HTML' => ["<?php namespace App\\Providers\\Filament { class H { public function a() { } } use Filament; } ?>\n<p>x</p>\n<?php class AdminPanelProvider extends Filament\\PanelProvider { public function panel( }"],
        ];
    }

    /**
     * A declaration still counts behind a modifier or an attribute, so the import above it
     * stands despite a spare brace after it.
     */
    #[DataProvider('declarationsBeforeASpareBrace')]
    public function test_the_fallback_keeps_an_import_above_a_modified_declaration(string $declaration): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        file_put_contents($filamentDir.'/AdminPanelProvider.php', "<?php\nnamespace App\\Providers\\Filament;\nuse Filament\\PanelProvider as Base;\n{$declaration} AdminPanelProvider extends Base { public function panel() { } } }\n");

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function declarationsBeforeASpareBrace(): array
    {
        return [
            'final' => ['final class'],
            'abstract' => ['abstract class'],
            'readonly' => ['readonly class'],
            'an attribute' => ['#[Panel] class'],
        ];
    }

    /**
     * The recovery holds no more of a broken file's tokens at once than the lexing it streams
     * through TokenPieces (#292): a provider followed by some 600 KB of code, with the word
     * `use` in a comment so an import reader cannot skip it unread, is recovered under a
     * memory_limit far below what the tokens of the whole file take.
     *
     * In a process of its own, so the limit is real and a regression fails as a fatal error
     * rather than passing on a generous suite limit. The command is an argument list, so no
     * shell reads PHP_BINARY, whatever its path holds. The parser throws, as a consumer's may,
     * so the recovery runs alone and the parse's own memory is not what is measured.
     */
    public function test_the_fallback_recovers_a_large_broken_provider_in_bounded_memory(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        file_put_contents(
            $filamentDir.'/AdminPanelProvider.php',
            "<?php\nnamespace App\\Providers\\Filament;\n// used\nclass AdminPanelProvider extends PanelProvider { public function panel( }\n\$a = ["
            .str_repeat("1,2,3,4,5,6,7,8,9,10,\n", 28000)."];\n"
        );

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $process = proc_open(
            [
                PHP_BINARY, '-d', 'memory_limit=48M', '-d', 'xdebug.mode=off', '-d', 'display_errors=stderr',
                '-r', 'require $argv[1]; echo "\nRESULT> ", var_export((new '.FilamentPanelDetector::class.'(new '.FakeRecordingParser::class.'(new \RuntimeException("parser exploded"))))->isConfigured($argv[2]), true), "\n";',
                dirname(__DIR__, 3).'/vendor/autoload.php', $this->testDir,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertSame(1, preg_match('/^RESULT> (.*)$/m', $output, $match), $output);
        $this->assertSame('true', $match[1]);
    }

    /**
     * The recovery reads the file's namespaces and imports once, not once per class it finds:
     * a broken file declaring a thousand classes took seconds when each was resolved by lexing
     * the source again. CPU time rather than wall clock, so a loaded machine does not decide it,
     * measured against stripping the same source, which the recovery does once in any case.
     */
    public function test_the_fallback_reads_a_file_of_many_classes_in_time_linear_in_its_size(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $source = "<?php\n\nnamespace App\\Providers\\Filament;\n\n// PanelProvider\n";

        for ($i = 0; $i < 3000; $i++) {
            $source .= "class C{$i} extends Base{$i} { public function a() { return 1; } }\n";
        }

        $source .= "class Broken {\n    public function panel(\n}\n";
        file_put_contents($filamentDir.'/Classes.php', $source);

        $baseline = INF;
        $elapsed = INF;

        // The fastest of two runs each, so one stall does not decide it.
        for ($run = 0; $run < 2; $run++) {
            $start = $this->cpuSeconds();
            FileParser::stripCommentsAndStrings($source);
            $baseline = min($baseline, $this->cpuSeconds() - $start);

            $parser = new AstParser();
            $start = $this->cpuSeconds();
            $configured = (new FilamentPanelDetector($parser))->isConfigured($this->testDir);
            $elapsed = min($elapsed, $this->cpuSeconds() - $start);

            $this->assertFalse($configured);
            $this->assertTrue($parser->hasFailure($filamentDir.'/Classes.php'));
        }

        // A 1-second floor keeps timer resolution on a fast machine out of the result.
        $this->assertLessThan(max(50 * $baseline, 1.0), $elapsed, sprintf('%.1f ms against stripping\'s %.1f ms of CPU time', $elapsed * 1e3, $baseline * 1e3));
    }

    /**
     * CPU time used by this process. Unlike wall-clock time, other processes on a
     * loaded machine do not inflate it.
     */
    private function cpuSeconds(): float
    {
        $usage = getrusage();
        $this->assertIsArray($usage);

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
            + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
    }

    /**
     * An error-recovering parser rebuilds what it can and logs the file anyway, so it can hand
     * back a usable class from a file it also reported as a failure. That AST is better evidence
     * than a regex and is used as-is -- but it came out of a file that would not parse, so it is
     * still a recovery and the log has to say so.
     *
     * The two paths would otherwise be indistinguishable, since both end in recordRecovery(). So
     * the class the parser rebuilt is deliberately named differently from the one the regex would
     * read off the file, and only the rebuilt name is registered: true is reachable only if the
     * AST won.
     */
    public function test_records_a_recovery_when_the_parser_supplies_a_partial_ast(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);

        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, <<<'PHP'
<?php

namespace App\Providers\Filament;

use Filament\Panel\PanelProvider;

class RegexWouldSayThis extends PanelProvider
{
    public function panel(
}
PHP);

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AstSaysThis');

        // What an error-recovering parser returns: the class it rebuilt, plus a logged failure.
        // Unwrapped by the namespace so it is a top-level node, which is all the fake filters.
        $rebuilt = (new AstParser())->parseCode("<?php\nclass AstSaysThis extends PanelProvider {}\n");

        $parser = new FakeRecordingParser(null, $rebuilt, [$providerFile]);

        $this->assertTrue((new FilamentPanelDetector($parser))->isConfigured($this->testDir));
        $this->assertSame([$providerFile], $parser->recoveries());
    }

    /**
     * Filament's make:filament-panel writes to app/Providers/Filament, but nothing stops an
     * application grouping its panels one directory further down. A provider there is every bit
     * as registered, and answering false for it skips every check gated on this.
     */
    public function test_detects_a_panel_provider_one_directory_below_filament(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writePanelProvider('Filament/Admin', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\Admin\\AdminPanelProvider');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_detects_a_panel_provider_in_a_directory_other_than_filament(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writePanelProvider('Panels', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Panels\\AdminPanelProvider');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_detects_a_panel_provider_three_directories_down(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writePanelProvider('Filament/Panels/Admin', 'AdminPanelProvider');
        $this->registerProviderInConfigApp('App\\Providers\\Filament\\Panels\\Admin\\AdminPanelProvider');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_the_deprecated_package_detector_entry_point_finds_a_nested_provider(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writePanelProvider('Filament/Admin', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\Admin\\AdminPanelProvider');

        $this->assertTrue(PackageDetector::isFilamentConfigured($this->testDir));
    }

    public function test_a_nested_file_that_is_not_a_panel_provider_does_not_count(): void
    {
        $this->createComposerLock(['filament/filament']);

        $dir = $this->testDir.'/app/Providers/Filament/Admin';
        mkdir($dir, 0755, true);
        file_put_contents($dir.'/AppServiceProvider.php', self::NOT_A_PANEL_PROVIDER);

        $this->registerProviderInBootstrap('App\\Providers\\AppServiceProvider');

        $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_a_nested_panel_provider_that_is_not_registered_does_not_count(): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->writePanelProvider('Filament/Admin', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\AppServiceProvider');

        $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * One walk replaced two directory listings, the first of which was inside the second's tree.
     * Each file has to be handed to the parser once, in an order that does not depend on the
     * filesystem's.
     */
    public function test_each_provider_file_is_parsed_once_in_sorted_order(): void
    {
        $this->createComposerLock(['filament/filament']);
        $nested = $this->writePanelProvider('Filament/Admin', 'AdminPanelProvider');
        $flat = $this->writePanelProvider('Filament', 'AppPanelProvider');
        $root = $this->writePanelProvider('', 'RootPanelProvider');

        $parser = new FakeRecordingParser();

        $this->assertFalse((new FilamentPanelDetector($parser))->isConfigured($this->testDir));

        $expected = [$nested, $flat, $root];
        sort($expected);

        $this->assertSame($expected, $parser->parsedPaths);
    }

    /**
     * A link back up the tree would make a walk that follows links run until the path is too
     * long to open. Links are not followed, so the walk ends and the real provider is found once.
     */
    public function test_a_symlinked_directory_loop_neither_hangs_nor_hides_the_provider(): void
    {
        $this->createComposerLock(['filament/filament']);
        $provider = $this->writePanelProvider('Filament/Admin', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\Admin\\AdminPanelProvider');

        if (! @symlink($this->testDir.'/app/Providers', $this->testDir.'/app/Providers/Filament/Loop')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        $parser = new FakeRecordingParser();
        (new FilamentPanelDetector($parser))->isConfigured($this->testDir);

        $this->assertSame([$provider], $parser->parsedPaths);
        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_an_unreadable_directory_does_not_lose_a_provider_elsewhere(): void
    {
        $this->skipWhenPermissionsAreNotEnforced();

        $this->createComposerLock(['filament/filament']);
        $this->writePanelProvider('Panels', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Panels\\AdminPanelProvider');

        $locked = $this->testDir.'/app/Providers/Filament';
        mkdir($locked.'/Admin', 0755, true);
        chmod($locked, 0000);

        try {
            $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);
        } finally {
            chmod($locked, 0755);
        }

        $this->assertTrue($result);
    }

    public function test_an_unreadable_providers_directory_answers_false_rather_than_throwing(): void
    {
        $this->skipWhenPermissionsAreNotEnforced();

        $this->createComposerLock(['filament/filament']);
        $this->writePanelProvider('Filament', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $providers = $this->testDir.'/app/Providers';
        chmod($providers, 0000);

        try {
            $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);
        } finally {
            chmod($providers, 0755);
        }

        $this->assertFalse($result);
    }

    /**
     * A provider kept elsewhere and linked into app/Providers is as registered as one written
     * there, and the flat globs this walk replaced always found it.
     */
    public function test_detects_a_panel_provider_reached_through_a_file_link(): void
    {
        $this->createComposerLock(['filament/filament']);

        $shared = $this->testDir.'/shared';
        mkdir($shared, 0755, true);
        mkdir($this->testDir.'/app/Providers/Filament', 0755, true);
        file_put_contents($shared.'/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));

        if (! @symlink($shared.'/AdminPanelProvider.php', $this->testDir.'/app/Providers/Filament/AdminPanelProvider.php')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    public function test_detects_a_panel_provider_reached_through_a_directory_link(): void
    {
        $this->createComposerLock(['filament/filament']);

        $panels = $this->testDir.'/packages/panels';
        mkdir($panels, 0755, true);
        mkdir($this->testDir.'/app/Providers', 0755, true);
        file_put_contents($panels.'/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));

        if (! @symlink($panels, $this->testDir.'/app/Providers/Filament')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * A host whose error handler throws on every warning must not lose the verdict to one file it
     * cannot read, any more than an unreadable directory loses it.
     */
    public function test_an_unreadable_file_neither_warns_nor_loses_a_provider_elsewhere(): void
    {
        $this->skipWhenPermissionsAreNotEnforced();

        $this->createComposerLock(['filament/filament']);
        $this->writePanelProvider('Panels', 'AdminPanelProvider');
        $locked = $this->writePanelProvider('Filament/Admin', 'LockedPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Panels\\AdminPanelProvider');

        chmod($locked, 0000);
        set_error_handler(static function (int $errno, string $message): never {
            throw new \ErrorException($message, 0, $errno);
        });

        try {
            $result = (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir);
        } finally {
            restore_error_handler();
            chmod($locked, 0644);
        }

        $this->assertTrue($result);
    }

    /**
     * Panels shared between applications live outside any one of them, linked in. The globs
     * this walk replaced read straight through such a link, so the walk has to as well.
     */
    public function test_a_directory_link_out_of_the_project_is_walked(): void
    {
        $outside = sys_get_temp_dir().'/shield-ci-shared-panels-'.uniqid();

        try {
            $this->createComposerLock(['filament/filament']);
            mkdir($outside, 0755, true);
            mkdir($this->testDir.'/app/Providers', 0755, true);
            file_put_contents($outside.'/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));
            $this->symlinkOrSkip($outside, $this->testDir.'/app/Providers/Filament');
            $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

            $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
        } finally {
            $this->removeDirectory($outside);
        }
    }

    public function test_a_monorepo_application_whose_providers_directory_is_a_link_out_is_walked(): void
    {
        $base = $this->testDir.'/apps/web';
        $this->makeApplicationAt($base, 'App\\Providers\\Filament\\AdminPanelProvider');

        $shared = $this->testDir.'/monorepo/shared/Providers';
        mkdir($shared.'/Filament', 0755, true);
        file_put_contents($shared.'/Filament/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));
        mkdir($base.'/app', 0755, true);
        $this->symlinkOrSkip($shared, $base.'/app/Providers');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($base));
    }

    public function test_a_monorepo_application_whose_app_directory_is_a_link_out_is_walked(): void
    {
        $base = $this->testDir.'/apps/web';
        $this->makeApplicationAt($base, 'App\\Providers\\Filament\\AdminPanelProvider');

        $app = $this->testDir.'/src/app';
        mkdir($app.'/Providers/Filament', 0755, true);
        file_put_contents($app.'/Providers/Filament/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));
        $this->symlinkOrSkip($app, $base.'/app');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($base));
    }

    /**
     * realpath() keeps the case it was given on a case-insensitive filesystem, so the base path
     * and a link target can spell one directory two ways.
     */
    public function test_a_base_path_spelled_in_another_case_still_follows_a_link_inside_it(): void
    {
        $this->skipUnlessCaseInsensitive();

        $real = $this->testDir.'/CaseApp';
        $this->makeApplicationAt($real, 'App\\Providers\\Filament\\AdminPanelProvider');

        mkdir($real.'/packages/panels', 0755, true);
        mkdir($real.'/app/Providers', 0755, true);
        file_put_contents($real.'/packages/panels/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));
        $this->symlinkOrSkip($real.'/packages/panels', $real.'/app/Providers/Filament');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir.'/caseapp'));
    }

    /**
     * Dependencies are someone else's panels and a great many files. Refused wherever the link
     * points, including a provider directory linked straight into vendor/.
     */
    public function test_a_directory_link_into_vendor_is_not_walked(): void
    {
        $this->assertLinkedDirectoryIsNotWalked($this->testDir.'/vendor/acme/panels', 'Lib');
    }

    public function test_a_panel_directory_linked_into_vendor_is_not_walked(): void
    {
        $this->assertLinkedDirectoryIsNotWalked($this->testDir.'/vendor/acme/panels', 'Filament');
    }

    public function test_a_directory_link_into_node_modules_is_not_walked(): void
    {
        $this->assertLinkedDirectoryIsNotWalked($this->testDir.'/node_modules/acme', 'Lib');
    }

    public function test_vendor_is_refused_whatever_case_the_link_spells_it_in(): void
    {
        $this->skipUnlessCaseInsensitive();

        mkdir($this->testDir.'/vendor/acme', 0755, true);

        $this->assertLinkedDirectoryIsNotWalked($this->testDir.'/VENDOR/acme', 'Lib');
    }

    /**
     * Only the segments below the project are dependency directories: one checked out inside
     * someone's vendor/ is still an application.
     */
    public function test_a_project_that_itself_lives_under_vendor_is_still_walked(): void
    {
        $base = $this->testDir.'/vendor/acme/app';
        $this->makeApplicationAt($base, 'App\\Providers\\Filament\\AdminPanelProvider');

        mkdir($base.'/app/Providers/Filament', 0755, true);
        file_put_contents($base.'/app/Providers/Filament/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($base));
    }

    /**
     * The project's own path is not a dependency directory, and neither is the part of it a link
     * target shares: panels kept beside a project that lives under vendor/ are still panels.
     */
    public function test_an_outside_target_sharing_the_projects_vendor_prefix_is_walked(): void
    {
        $base = $this->testDir.'/vendor/proj';
        $this->makeApplicationAt($base, 'App\\Providers\\Filament\\AdminPanelProvider');

        $shared = $this->testDir.'/vendor/shared/Filament';
        mkdir($shared, 0755, true);
        file_put_contents($shared.'/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));
        mkdir($base.'/app/Providers', 0755, true);
        $this->symlinkOrSkip($shared, $base.'/app/Providers/Filament');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($base));
    }

    public function test_a_monorepo_under_vendor_whose_app_directory_is_a_link_is_walked(): void
    {
        $mono = $this->testDir.'/vendor/mono';
        $base = $mono.'/apps/admin';
        $this->makeApplicationAt($base, 'App\\Providers\\Filament\\AdminPanelProvider');

        mkdir($mono.'/shared/app/Providers/Filament', 0755, true);
        file_put_contents($mono.'/shared/app/Providers/Filament/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Filament', 'AdminPanelProvider'));
        $this->symlinkOrSkip($mono.'/shared/app', $base.'/app');

        $this->assertTrue((new FilamentPanelDetector(new AstParser()))->isConfigured($base));
    }

    public function test_an_outside_target_with_its_own_vendor_segment_is_still_refused(): void
    {
        $base = $this->testDir.'/vendor/proj';
        $this->makeApplicationAt($base, 'App\\Providers\\Lib\\AdminPanelProvider');

        $target = $this->testDir.'/vendor/shared/vendor/x';
        mkdir($target, 0755, true);
        file_put_contents($target.'/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Lib', 'AdminPanelProvider'));
        mkdir($base.'/app/Providers', 0755, true);
        $this->symlinkOrSkip($target, $base.'/app/Providers/Lib');

        $parser = new FakeRecordingParser();
        (new FilamentPanelDetector($parser))->isConfigured($base);

        $this->assertSame([], $parser->parsedPaths);
        $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($base));
    }

    /**
     * Once app/Providers is a link out, app/ is no longer above the walk's start, and a link back
     * to it would walk the rest of the application. It is refused all the same.
     */
    public function test_a_link_back_to_the_app_directory_from_outside_is_not_walked(): void
    {
        $this->makeApplicationAt($this->testDir, 'App\\Filament\\OtherPanelProvider');

        $shared = $this->testDir.'/shared/Providers';
        mkdir($shared, 0755, true);
        mkdir($this->testDir.'/app/Filament', 0755, true);
        file_put_contents($this->testDir.'/app/Filament/OtherPanelProvider.php', self::panelProviderSource('App\\Filament', 'OtherPanelProvider'));
        $this->symlinkOrSkip($shared, $this->testDir.'/app/Providers');
        $this->symlinkOrSkip($this->testDir.'/app', $shared.'/Back');

        $parser = new FakeRecordingParser();
        (new FilamentPanelDetector($parser))->isConfigured($this->testDir);

        $this->assertSame([], $parser->parsedPaths);
        $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * A link to the project root, to the directory above it, or to app/ brings the whole
     * project -- or the whole machine -- into range. None of them is entered.
     */
    public function test_a_link_to_the_project_root_is_not_walked(): void
    {
        $this->assertWalkStopsAtLinkTo($this->testDir, 'packages/RootPanelProvider.php');
    }

    public function test_a_link_to_the_directory_above_the_project_is_not_walked(): void
    {
        $this->assertWalkStopsAtLinkTo(dirname($this->testDir), 'packages/RootPanelProvider.php');
    }

    public function test_a_link_to_the_app_directory_is_not_walked(): void
    {
        $this->assertWalkStopsAtLinkTo($this->testDir.'/app', 'app/Other/OtherPanelProvider.php');
    }

    public function test_a_providers_directory_that_is_a_link_to_the_project_root_walks_nothing(): void
    {
        $this->createComposerLock(['filament/filament']);
        mkdir($this->testDir.'/app', 0755, true);
        mkdir($this->testDir.'/Panels', 0755, true);
        file_put_contents($this->testDir.'/Panels/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\Panels', 'AdminPanelProvider'));
        $this->registerProviderInBootstrap('App\\Providers\\Panels\\AdminPanelProvider');
        $this->symlinkOrSkip($this->testDir, $this->testDir.'/app/Providers');

        $parser = new FakeRecordingParser();
        (new FilamentPanelDetector($parser))->isConfigured($this->testDir);

        $this->assertSame([], $parser->parsedPaths);
        $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * Link app/Providers/Up to $target, put a panel-provider-like file at $decoy below the
     * project, and assert the walk ends having parsed only the real provider.
     */
    private function assertWalkStopsAtLinkTo(string $target, string $decoy): void
    {
        $this->createComposerLock(['filament/filament']);
        $provider = $this->writePanelProvider('Filament', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        foreach ([$decoy, 'vendor/acme/VendorPanelProvider.php', 'node_modules/acme/VendorPanelProvider.php'] as $file) {
            $path = $this->testDir.'/'.$file;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }

            file_put_contents($path, self::panelProviderSource('Acme', basename($file, '.php')));
        }

        $this->symlinkOrSkip($target, $this->testDir.'/app/Providers/Up');

        $parser = new FakeRecordingParser();
        (new FilamentPanelDetector($parser))->isConfigured($this->testDir);

        $this->assertSame([$provider], $parser->parsedPaths);
    }

    /**
     * Link app/Providers/$linkName to $target, holding a registered panel provider, and assert
     * the walk never parses it.
     */
    private function assertLinkedDirectoryIsNotWalked(string $target, string $linkName): void
    {
        $this->createComposerLock(['filament/filament']);
        $real = $this->writePanelProvider('Real', 'RealPanelProvider');

        if (! is_dir($target)) {
            mkdir($target, 0755, true);
        }

        file_put_contents($target.'/AdminPanelProvider.php', self::panelProviderSource('App\\Providers\\'.$linkName, 'AdminPanelProvider'));
        $this->registerProviderInBootstrap('App\\Providers\\'.$linkName.'\\AdminPanelProvider');
        $this->symlinkOrSkip($target, $this->testDir.'/app/Providers/'.$linkName);

        $parser = new FakeRecordingParser();
        (new FilamentPanelDetector($parser))->isConfigured($this->testDir);

        $this->assertSame([$real], $parser->parsedPaths);
        $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir));
    }

    /**
     * Give the application at $base a composer.lock with Filament and $providerClass registered.
     */
    private function makeApplicationAt(string $base, string $providerClass): void
    {
        $this->createComposerLock(['filament/filament']);
        $this->registerProviderInBootstrap($providerClass);

        if (! is_dir($base)) {
            mkdir($base, 0755, true);
        }

        rename($this->testDir.'/composer.lock', $base.'/composer.lock');
        rename($this->testDir.'/bootstrap', $base.'/bootstrap');
    }

    private function symlinkOrSkip(string $target, string $link): void
    {
        if (! @symlink($target, $link)) {
            $this->markTestSkipped('symlink() is not available here');
        }
    }

    private function skipUnlessCaseInsensitive(): void
    {
        mkdir($this->testDir.'/CaseProbe');
        $insensitive = is_dir($this->testDir.'/caseprobe');
        rmdir($this->testDir.'/CaseProbe');

        if (! $insensitive) {
            $this->markTestSkipped('the filesystem here is case-sensitive');
        }
    }

    private function skipWhenPermissionsAreNotEnforced(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('chmod() does not lock a directory on Windows');
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads a directory whatever its mode');
        }
    }

    /**
     * Write a panel provider under app/Providers/$subdirectory, namespaced to match, and return
     * its path.
     */
    private function writePanelProvider(string $subdirectory, string $className): string
    {
        $dir = $this->testDir.'/app/Providers'.($subdirectory === '' ? '' : '/'.$subdirectory);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $namespace = 'App\\Providers'.($subdirectory === '' ? '' : '\\'.str_replace('/', '\\', $subdirectory));
        $path = $dir.'/'.$className.'.php';

        file_put_contents($path, self::panelProviderSource($namespace, $className));

        return $path;
    }

    private static function panelProviderSource(string $namespace, string $className): string
    {
        return <<<PHP
<?php

namespace {$namespace};

use Filament\\Panel\\PanelProvider;

class {$className} extends PanelProvider
{
}
PHP;
    }

    public function test_panel_providers_is_empty_without_a_providers_directory(): void
    {
        $detector = new FilamentPanelDetector(new AstParser());

        $this->assertSame([], $detector->panelProviders($this->testDir));

        mkdir($this->testDir.'/app/Providers', 0755, true);

        $this->assertSame([], $detector->panelProviders($this->testDir));
    }

    /**
     * make:filament-panel writes app/Providers/Filament/AdminPanelProvider.php; older providers
     * sit in app/Providers and an application may group them deeper. Each is listed with its
     * path and the class it declares, registered or not, and nothing else under app/Providers.
     */
    public function test_panel_providers_lists_every_provider_at_any_depth_by_path(): void
    {
        $this->createComposerLock(['filament/filament']);
        $root = $this->writePanelProvider('', 'RootPanelProvider');
        $nested = $this->writePanelProvider('Filament/Panels/Billing', 'BillingPanelProvider');
        $admin = $this->writePanelProvider('Filament', 'AdminPanelProvider');
        file_put_contents($this->testDir.'/app/Providers/AppServiceProvider.php', self::NOT_A_PANEL_PROVIDER);
        $this->registerProviderInBootstrap('App\\Providers\\AppServiceProvider');

        $this->assertSame([
            ['path' => $admin, 'class' => 'App\\Providers\\Filament\\AdminPanelProvider'],
            ['path' => $nested, 'class' => 'App\\Providers\\Filament\\Panels\\Billing\\BillingPanelProvider'],
            ['path' => $root, 'class' => 'App\\Providers\\RootPanelProvider'],
        ], (new FilamentPanelDetector(new AstParser()))->panelProviders($this->testDir));
    }

    /**
     * The list answers a question about files, so a provider left behind after Filament was
     * removed is still listed; isConfigured() is the one that asks about the install.
     */
    public function test_panel_providers_lists_a_provider_without_filament_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);
        $admin = $this->writePanelProvider('Filament', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $detector = new FilamentPanelDetector(new AstParser());

        $this->assertSame(
            [['path' => $admin, 'class' => 'App\\Providers\\Filament\\AdminPanelProvider']],
            $detector->panelProviders($this->testDir)
        );
        $this->assertFalse($detector->isConfigured($this->testDir));
    }

    public function test_panel_providers_lists_a_provider_that_does_not_parse_and_records_the_recovery(): void
    {
        $filamentDir = $this->testDir.'/app/Providers/Filament';
        mkdir($filamentDir, 0755, true);
        $providerFile = $filamentDir.'/AdminPanelProvider.php';
        file_put_contents($providerFile, "<?php\n\nnamespace App\\Providers\\Filament;\n\nuse Filament\\PanelProvider;\n\nclass AdminPanelProvider extends PanelProvider\n{\n    public function panel(\n}\n");

        $parser = new AstParser();

        $this->assertSame(
            [['path' => $providerFile, 'class' => 'App\\Providers\\Filament\\AdminPanelProvider']],
            (new FilamentPanelDetector($parser))->panelProviders($this->testDir)
        );
        $this->assertTrue($parser->hasFailure($providerFile));
        $this->assertSame([$providerFile], $parser->recoveries());
    }

    /**
     * isConfigured() is the list plus the install and registration checks: the same provider
     * listed both times, configured only once it is registered.
     */
    public function test_is_configured_is_the_listed_providers_installed_and_registered(): void
    {
        $this->createComposerLock(['filament/filament']);
        $admin = $this->writePanelProvider('Filament', 'AdminPanelProvider');
        $this->registerProviderInBootstrap('App\\Providers\\AppServiceProvider');

        $detector = new FilamentPanelDetector(new AstParser());
        $listed = [['path' => $admin, 'class' => 'App\\Providers\\Filament\\AdminPanelProvider']];

        $this->assertSame($listed, $detector->panelProviders($this->testDir));
        $this->assertFalse($detector->isConfigured($this->testDir));

        PackageDetector::clearCache();
        $this->registerProviderInBootstrap('App\\Providers\\Filament\\AdminPanelProvider');

        $this->assertSame($listed, $detector->panelProviders($this->testDir));
        $this->assertTrue($detector->isConfigured($this->testDir));
    }

    /**
     * The list is asked as quietly as the verdict (#124): a base outside open_basedir, or an
     * app/Providers linked out of it, lists nothing rather than warning out to a host handler
     * that throws, and the same application inside lists its provider.
     */
    public function test_panel_providers_lists_nothing_outside_open_basedir(): void
    {
        $root = $this->makeOpenBasedirFixture(self::configuredApplication('out/') + self::configuredApplication('in/control/'));

        try {
            mkdir($root.'/in/linked/app', 0777, true);
            $this->assertTrue(symlink($root.'/out/app/Providers', $root.'/in/linked/app/Providers'));

            $cases = [];

            foreach (['control' => '/in/control', 'linked' => '/in/linked', 'outside' => '/out'] as $label => $base) {
                $cases[$label] = 'array_column((new \\'.FilamentPanelDetector::class.'(new \\'.AstParser::class.'()))->panelProviders('.var_export($root.$base, true).'), \'class\')';
            }

            foreach (['laravel', 'strict'] as $handler) {
                $this->assertSame(
                    ['control' => (string) json_encode(['App\\Providers\\Filament\\AdminPanelProvider']), 'linked' => '[]', 'outside' => '[]', '(printed)' => ''],
                    $this->evaluateUnderOpenBasedir($cases, $handler, [$root.'/in']),
                    $handler
                );
            }
        } finally {
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * A base path outside open_basedir, or an app/Providers that links out of it, reads as an
     * application with no panel provider (#124): false under a host handler that throws on
     * warnings, where the same application inside open_basedir answers true.
     */
    public function test_is_configured_answers_false_for_providers_outside_open_basedir(): void
    {
        $files = self::configuredApplication('out/') + self::configuredApplication('in/control/') + self::configuredApplication('in/linked/');

        foreach (array_keys($files) as $path) {
            if (str_starts_with($path, 'in/linked/app/Providers/')) {
                unset($files[$path]);
            }
        }

        $root = $this->makeOpenBasedirFixture($files);

        try {
            is_dir($root.'/in/linked/app') || mkdir($root.'/in/linked/app', 0777, true);
            $this->assertTrue(symlink($root.'/out/app/Providers', $root.'/in/linked/app/Providers'));

            $cases = [];

            foreach (['control' => '/in/control', 'linked' => '/in/linked', 'outside' => '/out'] as $label => $base) {
                $cases[$label] = self::isConfiguredExpression($root.$base);
            }

            foreach (['laravel', 'strict'] as $handler) {
                $this->assertSame(
                    ['control' => 'true', 'linked' => 'false', 'outside' => 'false', '(printed)' => ''],
                    $this->evaluateUnderOpenBasedir($cases, $handler, [$root.'/in']),
                    $handler
                );
            }
        } finally {
            PackageDetector::clearCache();
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * open_basedir may allow the files the verdict needs - the lock, app/Providers and
     * bootstrap/ - and not the base or its app/ above them. Resolving those to real paths must
     * not warn out to a host handler that throws (#124): the providers are still walked and the
     * panel is found.
     */
    public function test_is_configured_walks_providers_whose_base_open_basedir_refuses(): void
    {
        $root = $this->makeOpenBasedirFixture(self::configuredApplication('project/'));

        try {
            $base = $root.'/project';
            $allowed = [$base.'/composer.lock', $base.'/app/Providers', $base.'/bootstrap'];

            foreach (['laravel', 'strict'] as $handler) {
                $this->assertSame(
                    ['configured' => 'true', '(printed)' => ''],
                    $this->evaluateUnderOpenBasedir(['configured' => self::isConfiguredExpression($base)], $handler, $allowed),
                    $handler
                );
            }
        } finally {
            PackageDetector::clearCache();
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * A refused base spelled through a link still has its own location told apart from what the
     * walk adds below it, where open_basedir allows app/ and so lets is_link() prove app/ is no
     * link: a project that lives under someone's vendor/ is walked, as it is when spelled by its
     * real path (#124). A panel linked in from the project's own vendor/ is still refused,
     * whichever way the base is spelled.
     *
     * Where open_basedir allows only app/Providers, nothing proves app/ is no link, so the
     * project's real path is unknown and shares no prefix with the walk: the vendor/ the project
     * lives under refuses it, however the base is spelled. A missed panel, pinned here, is the
     * price of never letting a spelling hide the project's own vendor/.
     */
    public function test_a_refused_base_spelled_through_a_link_below_vendor_is_still_walked(): void
    {
        $files = self::configuredApplication('vendor/acme/project/') + self::configuredApplication('plain/project/') + self::configuredApplication('deps/project/');
        $panel = 'deps/project/app/Providers/Filament/AdminPanelProvider.php';
        $files['deps/project/vendor/panels/AdminPanelProvider.php'] = $files[$panel];
        unset($files[$panel]);
        $root = $this->makeOpenBasedirFixture($files);
        $link = $root.'-link';

        try {
            $this->assertTrue(symlink($root, $link));
            $this->assertTrue(symlink($root.'/deps/project/vendor/panels', $root.'/deps/project/app/Providers/Filament'));
            $relatives = ['vendor' => '/vendor/acme/project', 'plain' => '/plain/project', 'deps' => '/deps/project'];
            $cases = [];

            foreach ($relatives as $label => $relative) {
                $cases[$label.'-real'] = self::isConfiguredExpression($root.$relative);
                $cases[$label.'-linked'] = self::isConfiguredExpression($link.$relative);
            }

            $expected = [
                'vendor-real' => 'true',
                'vendor-linked' => 'true',
                'plain-real' => 'true',
                'plain-linked' => 'true',
                'deps-real' => 'false',
                'deps-linked' => 'false',
                '(printed)' => '',
            ];

            foreach (['app' => '/app', 'providers' => '/app/Providers'] as $mode => $allowedApp) {
                $allowed = [];

                foreach ($relatives as $relative) {
                    $real = $root.$relative;
                    $allowed = [...$allowed, $real.'/composer.lock', $real.$allowedApp, $real.'/bootstrap', $real.'/vendor'];
                }

                foreach (['laravel', 'strict'] as $handler) {
                    $this->assertSame(
                        $mode === 'app' ? $expected : array_replace($expected, ['vendor-real' => 'false', 'vendor-linked' => 'false']),
                        $this->evaluateUnderOpenBasedir($cases, $handler, $allowed),
                        $mode.' '.$handler
                    );
                }
            }
        } finally {
            PackageDetector::clearCache();

            if (is_link($link)) {
                unlink($link);
            }

            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * An app/Providers or app/ that links into the project's own vendor/ or node_modules/, or
     * into another vendor/ outside it, is refused when open_basedir refuses the base just as it
     * is without open_basedir: the link's target is not taken for the project (#124).
     */
    #[DataProvider('startsLinkedIntoDependencies')]
    public function test_a_start_linked_into_dependencies_is_refused_whether_or_not_the_base_is(string $link, string $target, string $allowed): void
    {
        $files = self::configuredApplication('proj/node_modules/@org/admin/')
            + self::configuredApplication('proj/vendor/acme/shell/')
            + self::configuredApplication('vendor/acme/shell/')
            + self::configuredApplication('proj/');

        foreach (array_keys($files) as $path) {
            if (str_starts_with($path, 'proj/app/')) {
                unset($files[$path]);
            }
        }

        $root = $this->makeOpenBasedirFixture($files);

        try {
            is_dir(dirname($root.'/'.$link)) || mkdir(dirname($root.'/'.$link), 0777, true);
            $this->assertTrue(symlink($root.'/'.$target, $root.'/'.$link));
            $base = $root.'/proj';

            $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($base));
            PackageDetector::clearCache();

            foreach (['strict', 'laravel'] as $handler) {
                $this->assertSame(
                    ['configured' => 'false', '(printed)' => ''],
                    $this->evaluateUnderOpenBasedir(
                        ['configured' => self::isConfiguredExpression($base)],
                        $handler,
                        [$base.'/composer.lock', $base.'/bootstrap', $root.'/'.$allowed]
                    ),
                    $handler
                );
            }
        } finally {
            PackageDetector::clearCache();
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * A base whose real path cannot be had - open_basedir refuses it and app/, and nothing
     * proves the way down is no link - shares no prefix with what the walk enters: a vendor/
     * in its spelling cannot hide the project's own vendor/ behind it, so a panel linked in
     * from there is refused as it is without open_basedir (#124).
     */
    #[DataProvider('unresolvedBasesWithVendorPanels')]
    public function test_an_unresolved_base_spelled_through_vendor_does_not_let_the_walk_into_vendor(bool $providersLinked, string $spelling): void
    {
        $files = [
            'proj/composer.lock' => (string) json_encode(['packages' => [['name' => 'filament/filament', 'version' => '3.0.0']]]),
            'proj/bootstrap/providers.php' => "<?php\nreturn [App\\Providers\\Filament\\AdminPanelProvider::class];\n",
            'proj/vendor/acme/panels/AdminPanelProvider.php' => self::configuredApplication('')['app/Providers/Filament/AdminPanelProvider.php'],
            ($providersLinked ? 'shared/providers' : 'proj/app/Providers').'/HorizonServiceProvider.php' => "<?php\n",
        ];
        $root = $this->makeOpenBasedirFixture($files);

        try {
            $providers = $root.($providersLinked ? '/shared/providers' : '/proj/app/Providers');

            if ($providersLinked) {
                mkdir($root.'/proj/app');
                $this->assertTrue(symlink($providers, $root.'/proj/app/Providers'));
            }

            $this->assertTrue(symlink($root.'/proj/vendor/acme/panels', $providers.'/Filament'));
            $this->assertTrue(symlink($root.'/proj', $root.'/proj/vendor/acme/lnk'));
            $base = $root.'/proj/vendor/acme/'.$spelling;

            $this->assertFalse((new FilamentPanelDetector(new AstParser()))->isConfigured($base));
            PackageDetector::clearCache();

            $allowed = [$root.'/proj/composer.lock', $root.'/proj/bootstrap', $providers, $root.'/proj/vendor/acme/panels'];

            foreach (['strict', 'laravel'] as $handler) {
                $this->assertSame(
                    ['configured' => 'false', '(printed)' => ''],
                    $this->evaluateUnderOpenBasedir(['configured' => self::isConfiguredExpression($base)], $handler, $allowed),
                    $handler
                );
            }
        } finally {
            PackageDetector::clearCache();
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * @return array<string, array{bool, string}> Whether app/Providers is a link to a shared
     *                                            directory, and the base's spelling below
     *                                            proj/vendor/acme/.
     */
    public static function unresolvedBasesWithVendorPanels(): array
    {
        return [
            'plain app/Providers, base spelled ../..' => [false, '../..'],
            'plain app/Providers, base spelled through a link' => [false, 'lnk'],
            'linked app/Providers, base spelled ../..' => [true, '../..'],
            'linked app/Providers, base spelled through a link' => [true, 'lnk'],
        ];
    }

    /**
     * The derivation the open_basedir tests above reach only in a child, pinned in-process: a
     * base whose real path cannot be read has the project's and app/'s real paths read off the
     * start's, so a project under vendor/ is walked; but not across a start that is a link, so
     * one into the project's own vendor/ is still refused. A base spelling that does not
     * resolve stands in for one open_basedir refuses, which in-process nothing can stage.
     */
    public function test_files_under_reads_an_unresolvable_base_off_the_start_only_across_no_link(): void
    {
        $project = $this->testDir.'/vendor/acme/project';
        $shell = $project.'/vendor/acme/shell';
        mkdir($project.'/app/Providers', 0777, true);
        mkdir($shell.'/app/Providers', 0777, true);
        file_put_contents($project.'/app/Providers/AdminPanelProvider.php', '<?php');
        file_put_contents($shell.'/app/Providers/ShellPanelProvider.php', '<?php');
        mkdir($this->testDir.'/linked/app', 0777, true);
        symlink($shell.'/app/Providers', $this->testDir.'/linked/app/Providers');
        $filesUnder = new \ReflectionMethod(FilamentPanelDetector::class, 'phpFilesUnder');
        $unresolvable = $this->testDir.'-gone/vendor/acme/project';

        $this->assertSame(
            [$project.'/app/Providers/AdminPanelProvider.php'],
            $filesUnder->invoke(null, $project.'/app/Providers', $unresolvable)
        );
        $this->assertSame([], $filesUnder->invoke(null, $this->testDir.'/linked/app/Providers', $unresolvable));
        $this->assertSame([], $filesUnder->invoke(null, $this->testDir.'/linked/app/Providers', $this->testDir.'/linked'));
    }

    /**
     * @return array<string, array{string, string, string}> Link, its target and the directory
     *                                                      open_basedir allows besides the
     *                                                      lock and bootstrap/, all under the
     *                                                      fixture root.
     */
    public static function startsLinkedIntoDependencies(): array
    {
        return [
            'app/Providers into the own vendor/' => ['proj/app/Providers', 'proj/vendor/acme/shell/app/Providers', 'proj/vendor'],
            'app/ into the own node_modules/' => ['proj/app', 'proj/node_modules/@org/admin/app', 'proj/node_modules'],
            'app/Providers into an outside vendor/' => ['proj/app/Providers', 'vendor/acme/shell/app/Providers', 'vendor'],
        ];
    }

    /**
     * FilamentPanelDetector::isConfigured() on $basePath, as an expression the open_basedir
     * child evaluates.
     */
    private static function isConfiguredExpression(string $basePath): string
    {
        return '(new \\'.FilamentPanelDetector::class.'(new \\'.AstParser::class.'()))->isConfigured('.var_export($basePath, true).')';
    }
}
