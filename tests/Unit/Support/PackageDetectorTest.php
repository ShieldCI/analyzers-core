<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\AstParser;
use ShieldCI\AnalyzersCore\Support\FilamentPanelDetector;
use ShieldCI\AnalyzersCore\Support\PackageDetector;
use ShieldCI\AnalyzersCore\Tests\Support\CreatesTestApplication;
use ShieldCI\AnalyzersCore\Tests\Support\EvaluatesUnderOpenBasedir;
use ShieldCI\AnalyzersCore\Tests\Support\RefusesReadsUnderStrictHandler;

class PackageDetectorTest extends TestCase
{
    use CreatesTestApplication;
    use EvaluatesUnderOpenBasedir;
    use RefusesReadsUnderStrictHandler;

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

    // =================================================================
    // Tests for hasPackage() - Core Functionality
    // =================================================================

    public function test_has_package_returns_true_when_package_is_installed(): void
    {
        $this->createComposerLock(['laravel/framework', 'laravel/nova', 'symfony/console']);

        $result = PackageDetector::hasPackage('laravel/nova', $this->testDir);

        $this->assertTrue($result);
    }

    public function test_has_package_returns_false_when_package_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework', 'symfony/console']);

        $result = PackageDetector::hasPackage('laravel/nova', $this->testDir);

        $this->assertFalse($result);
    }

    public function test_has_package_returns_false_when_composer_lock_does_not_exist(): void
    {
        // Don't create composer.lock file
        $result = PackageDetector::hasPackage('laravel/nova', $this->testDir);

        $this->assertFalse($result);
    }

    public function test_has_package_handles_empty_composer_lock(): void
    {
        file_put_contents($this->testDir.DIRECTORY_SEPARATOR.'composer.lock', '');

        $result = PackageDetector::hasPackage('laravel/nova', $this->testDir);

        $this->assertFalse($result);
    }

    public function test_has_package_handles_malformed_composer_lock(): void
    {
        file_put_contents($this->testDir.DIRECTORY_SEPARATOR.'composer.lock', 'this is not valid JSON{{{');

        $result = PackageDetector::hasPackage('laravel/nova', $this->testDir);

        $this->assertFalse($result);
    }

    public function test_has_package_with_similar_package_names(): void
    {
        $this->createComposerLock(['nova/nova', 'my-vendor/laravel-nova-addon']);

        // Should not match partial names
        $result = PackageDetector::hasPackage('laravel/nova', $this->testDir);

        $this->assertFalse($result);
    }

    public function test_has_package_is_case_sensitive(): void
    {
        $this->createComposerLock(['laravel/nova']);

        // Package names are case-sensitive in composer
        $result = PackageDetector::hasPackage('Laravel/Nova', $this->testDir);

        $this->assertFalse($result);
    }

    public function test_has_package_with_non_existent_directory(): void
    {
        $nonExistentPath = '/non/existent/path/to/nowhere';

        $result = PackageDetector::hasPackage('laravel/nova', $nonExistentPath);

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for hasNova()
    // =================================================================

    public function test_has_nova_returns_true_when_installed(): void
    {
        $this->createComposerLock(['laravel/nova']);

        $result = PackageDetector::hasNova($this->testDir);

        $this->assertTrue($result);
    }

    public function test_has_nova_returns_false_when_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $result = PackageDetector::hasNova($this->testDir);

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for hasFilament()
    // =================================================================

    public function test_has_filament_returns_true_when_installed(): void
    {
        $this->createComposerLock(['filamentphp/filament']);

        $result = PackageDetector::hasFilament($this->testDir);

        $this->assertTrue($result);
    }

    public function test_has_filament_returns_false_when_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $result = PackageDetector::hasFilament($this->testDir);

        $this->assertFalse($result);
    }

    public function test_has_filament_returns_true_for_v4_package_name(): void
    {
        // Filament v4 renamed the vendor from "filamentphp" to "filament"
        $this->createComposerLock(['filament/filament']);

        $result = PackageDetector::hasFilament($this->testDir);

        $this->assertTrue($result);
    }

    public function test_has_filament_uses_correct_vendor_name(): void
    {
        // Ensure it's looking for filamentphp/filament or filament/filament, not laravel/filament
        $this->createComposerLock(['laravel/filament']);

        $result = PackageDetector::hasFilament($this->testDir);

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for isFilamentConfigured()
    // =================================================================

    // =================================================================
    // Tests for hasTelescope()
    // =================================================================

    public function test_has_telescope_returns_true_when_installed(): void
    {
        $this->createComposerLock(['laravel/telescope']);

        $result = PackageDetector::hasTelescope($this->testDir);

        $this->assertTrue($result);
    }

    public function test_has_telescope_returns_false_when_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $result = PackageDetector::hasTelescope($this->testDir);

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for hasSanctum()
    // =================================================================

    public function test_has_sanctum_returns_true_when_installed(): void
    {
        $this->createComposerLock(['laravel/sanctum']);

        $result = PackageDetector::hasSanctum($this->testDir);

        $this->assertTrue($result);
    }

    public function test_has_sanctum_returns_false_when_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $result = PackageDetector::hasSanctum($this->testDir);

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for hasLivewire()
    // =================================================================

    public function test_has_livewire_returns_true_when_installed(): void
    {
        $this->createComposerLock(['livewire/livewire']);

        $result = PackageDetector::hasLivewire($this->testDir);

        $this->assertTrue($result);
    }

    public function test_has_livewire_returns_false_when_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $result = PackageDetector::hasLivewire($this->testDir);

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for hasHorizon()
    // =================================================================

    public function test_has_horizon_returns_true_when_installed(): void
    {
        $this->createComposerLock(['laravel/horizon']);

        $result = PackageDetector::hasHorizon($this->testDir);

        $this->assertTrue($result);
    }

    public function test_has_horizon_returns_false_when_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $result = PackageDetector::hasHorizon($this->testDir);

        $this->assertFalse($result);
    }

    // =================================================================
    // Tests for isHorizonConfigured()
    // =================================================================

    public function test_is_horizon_configured_returns_false_when_package_not_installed(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $result = PackageDetector::isHorizonConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_horizon_configured_returns_false_when_config_missing(): void
    {
        $this->createComposerLock(['laravel/horizon']);
        // Don't create config/horizon.php

        $result = PackageDetector::isHorizonConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_horizon_configured_returns_false_when_provider_missing(): void
    {
        $this->createComposerLock(['laravel/horizon']);

        // Create config but not provider
        $configDir = $this->testDir.'/config';
        mkdir($configDir, 0755, true);
        file_put_contents($configDir.'/horizon.php', '<?php return [];');

        $result = PackageDetector::isHorizonConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_horizon_configured_returns_false_when_provider_not_registered(): void
    {
        $this->createComposerLock(['laravel/horizon']);

        // Create config
        $configDir = $this->testDir.'/config';
        mkdir($configDir, 0755, true);
        file_put_contents($configDir.'/horizon.php', '<?php return [];');

        // Create provider
        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);
        file_put_contents($providersDir.'/HorizonServiceProvider.php', '<?php namespace App\Providers;');

        // Don't register it

        $result = PackageDetector::isHorizonConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_horizon_configured_returns_true_when_fully_configured(): void
    {
        $this->createComposerLock(['laravel/horizon']);

        // Create config
        $configDir = $this->testDir.'/config';
        mkdir($configDir, 0755, true);
        file_put_contents($configDir.'/horizon.php', '<?php return [];');

        // Create provider
        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);
        file_put_contents($providersDir.'/HorizonServiceProvider.php', '<?php namespace App\Providers;');

        // Register provider (Laravel 11 style)
        $this->registerProviderInBootstrap('App\\Providers\\HorizonServiceProvider');

        $result = PackageDetector::isHorizonConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_horizon_configured_detects_registration_in_config_app(): void
    {
        $this->createComposerLock(['laravel/horizon']);

        // Create config
        $configDir = $this->testDir.'/config';
        mkdir($configDir, 0755, true);
        file_put_contents($configDir.'/horizon.php', '<?php return [];');

        // Create provider
        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);
        file_put_contents($providersDir.'/HorizonServiceProvider.php', '<?php namespace App\Providers;');

        // Register provider (Laravel 10 style)
        $this->registerProviderInConfigApp('App\\Providers\\HorizonServiceProvider');

        $result = PackageDetector::isHorizonConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_horizon_configured_works_with_custom_namespace(): void
    {
        $this->createComposerLock(['laravel/horizon']);

        // Create config
        $configDir = $this->testDir.'/config';
        mkdir($configDir, 0755, true);
        file_put_contents($configDir.'/horizon.php', '<?php return [];');

        // Create provider with CUSTOM namespace
        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);

        $providerCode = <<<'PHP'
<?php

namespace Acme\Providers;

use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    //
}
PHP;
        file_put_contents($providersDir.'/HorizonServiceProvider.php', $providerCode);

        // Register provider with custom namespace
        $this->registerProviderInBootstrap('Acme\\Providers\\HorizonServiceProvider');

        $result = PackageDetector::isHorizonConfigured($this->testDir);

        $this->assertTrue($result);
    }

    public function test_is_horizon_configured_does_not_put_a_provider_without_a_namespace_in_app_providers(): void
    {
        $this->createComposerLock(['laravel/horizon']);

        // Create config
        $configDir = $this->testDir.'/config';
        mkdir($configDir, 0755, true);
        file_put_contents($configDir.'/horizon.php', '<?php return [];');

        // Create provider WITHOUT namespace declaration (unusual but possible)
        $providersDir = $this->testDir.'/app/Providers';
        mkdir($providersDir, 0755, true);

        $providerCode = <<<'PHP'
<?php

// No namespace declaration: this is the global HorizonServiceProvider

class HorizonServiceProvider
{
    //
}
PHP;
        file_put_contents($providersDir.'/HorizonServiceProvider.php', $providerCode);

        // App\Providers\HorizonServiceProvider is a different class from the global one
        $this->registerProviderInBootstrap('App\\Providers\\HorizonServiceProvider');

        $result = PackageDetector::isHorizonConfigured($this->testDir);

        $this->assertFalse($result);
    }

    public function test_is_horizon_configured_accepts_a_string_registration_in_bootstrap(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', <<<'PHP'
<?php

return [
    'App\Providers\HorizonServiceProvider',
];
PHP);

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_horizon_configured_accepts_a_string_registration_in_config_app(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('config/app.php', <<<'PHP'
<?php

return [
    'providers' => [
        'App\Providers\HorizonServiceProvider',
    ],
];
PHP);

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_horizon_configured_accepts_a_string_registration_with_a_custom_namespace(): void
    {
        $this->createInstalledHorizon('Acme\Providers');
        $this->writeAppFile('bootstrap/providers.php', <<<'PHP'
<?php

return [
    'Acme\Providers\HorizonServiceProvider',
];
PHP);

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_horizon_configured_accepts_a_stock_install_with_a_full_provider_file(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->registerProviderInBootstrap('App\\Providers\\HorizonServiceProvider');

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_horizon_configured_rejects_another_class_with_the_same_short_name(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->registerProviderInBootstrap('App\\Support\\HorizonServiceProvider');

        $this->assertFalse(PackageDetector::isHorizonConfigured($this->testDir));
    }

    #[DataProvider('horizonRegistrationsResolvedLikePhp')]
    public function test_is_horizon_configured_resolves_the_registered_name_like_php(string $providersFile): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function horizonRegistrationsResolvedLikePhp(): array
    {
        return [
            'qualified through an imported namespace' => [<<<'PHP'
<?php use App\Providers; return [Providers\HorizonServiceProvider::class];
PHP],
            'qualified relative to the file namespace' => [<<<'PHP'
<?php namespace App; return [Providers\HorizonServiceProvider::class];
PHP],
            'the second of two namespaces' => [<<<'PHP'
<?php namespace Foo; namespace App\Providers; return [HorizonServiceProvider::class];
PHP],
            'lower-case fully qualified name' => [<<<'PHP'
<?php return [app\providers\horizonserviceprovider::class];
PHP],
            'comments holding ; and , inside a group import' => [<<<'PHP'
<?php

use App\Providers\{
    // queues; workers, and the dashboard
    HorizonServiceProvider,
    /* more; later, maybe */
};

return [HorizonServiceProvider::class];
PHP],
        ];
    }

    public function test_is_horizon_configured_unescapes_a_double_quoted_registration(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $b = chr(92);
        $this->writeAppFile(
            'config/app.php',
            "<?php return ['providers' => [\"App{$b}{$b}Providers{$b}{$b}HorizonServiceProvider\"]];"
        );

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_horizon_configured_reads_a_provider_in_a_braced_namespace(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile(
            'app/Providers/HorizonServiceProvider.php',
            '<?php namespace Acme\Providers { class HorizonServiceProvider {} }'
        );
        $this->writeAppFile('bootstrap/providers.php', '<?php return [Acme\Providers\HorizonServiceProvider::class];');

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_horizon_configured_treats_a_provider_without_a_namespace_as_global(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('app/Providers/HorizonServiceProvider.php', '<?php class HorizonServiceProvider {}');
        $this->writeAppFile('bootstrap/providers.php', '<?php return [HorizonServiceProvider::class];');

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_horizon_configured_falls_back_to_app_providers_when_the_provider_cannot_be_read(): void
    {
        $this->createInstalledHorizon('Acme\Providers');
        $this->registerProviderInBootstrap('App\\Providers\\HorizonServiceProvider');

        $providerPath = $this->testDir.'/app/Providers/HorizonServiceProvider.php';
        chmod($providerPath, 0000);
        $previousHandler = set_error_handler(fn () => true);

        try {
            $result = PackageDetector::isHorizonConfigured($this->testDir);
        } finally {
            restore_error_handler();
            chmod($providerPath, 0644);
        }

        $this->assertTrue($result);
    }

    #[DataProvider('commentedOutHorizonRegistrations')]
    public function test_is_horizon_configured_ignores_a_commented_out_registration(string $providersFile): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertFalse(PackageDetector::isHorizonConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function commentedOutHorizonRegistrations(): array
    {
        return [
            '// line comment' => [<<<'PHP'
<?php

return [
    App\Providers\AppServiceProvider::class,
    // App\Providers\HorizonServiceProvider::class,
];
PHP],
            '# line comment' => [<<<'PHP'
<?php

return [
    App\Providers\AppServiceProvider::class,
    # App\Providers\HorizonServiceProvider::class,
];
PHP],
            'block comment' => [<<<'PHP'
<?php

return [
    App\Providers\AppServiceProvider::class,
    /* App\Providers\HorizonServiceProvider::class, */
];
PHP],
            'docblock mention' => [<<<'PHP'
<?php

/**
 * Register App\Providers\HorizonServiceProvider here once Horizon is wanted.
 */
return [
    App\Providers\AppServiceProvider::class,
];
PHP],
            'commented string' => [<<<'PHP'
<?php

return [
    App\Providers\AppServiceProvider::class,
    // 'App\Providers\HorizonServiceProvider',
];
PHP],
            'commented short name in a namespaced file' => [<<<'PHP'
<?php

namespace App\Providers;

return [
    AppServiceProvider::class,
    // HorizonServiceProvider::class
];
PHP],
        ];
    }

    public function test_is_horizon_configured_ignores_a_commented_out_registration_in_config_app(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('config/app.php', <<<'PHP'
<?php

return [
    'providers' => [
        App\Providers\AppServiceProvider::class,
        // App\Providers\HorizonServiceProvider::class,
    ],
];
PHP);

        $this->assertFalse(PackageDetector::isHorizonConfigured($this->testDir));
    }

    #[DataProvider('importsWithoutARegistration')]
    public function test_is_horizon_configured_does_not_count_an_import_as_a_registration(string $providersFile): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertFalse(PackageDetector::isHorizonConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function importsWithoutARegistration(): array
    {
        return [
            'import, commented short name' => ["<?php use App\Providers\HorizonServiceProvider; return [ // HorizonServiceProvider::class\n];"],
            'aliased import, commented alias' => ["<?php use App\Providers\HorizonServiceProvider as H; return [ // H::class\n];"],
            'group import, commented short name' => ["<?php use App\Providers\{HorizonServiceProvider}; return [ // HorizonServiceProvider::class\n];"],
        ];
    }

    #[DataProvider('importsWithARegistration')]
    public function test_is_horizon_configured_resolves_a_registration_through_an_import(string $providersFile): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function importsWithARegistration(): array
    {
        return [
            'import, short name' => ['<?php use App\Providers\HorizonServiceProvider; return [HorizonServiceProvider::class];'],
            'aliased import, alias' => ['<?php use App\Providers\HorizonServiceProvider as H; return [H::class];'],
            'import, full name registered as well' => ['<?php use App\Providers\HorizonServiceProvider; return [App\Providers\HorizonServiceProvider::class];'],
        ];
    }

    #[DataProvider('fullNamesOfAnotherClass')]
    public function test_is_service_provider_registered_matches_the_full_name_only_as_a_whole_name(string $providersFile): void
    {
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertFalse(PackageDetector::isServiceProviderRegistered('App\Providers\HorizonServiceProvider', $this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fullNamesOfAnotherClass(): array
    {
        return [
            'longer class name' => ['<?php return [App\Providers\HorizonServiceProviderLegacy::class];'],
            'deeper namespace' => ['<?php return [Modules\Billing\App\Providers\HorizonServiceProvider::class];'],
            'imported and registered under a deeper namespace' => ['<?php use Vendor\App\Providers\HorizonServiceProvider; return [Vendor\App\Providers\HorizonServiceProvider::class];'],
            'name continues past a backslash' => ['<?php return [App\Providers\HorizonServiceProvider\Inner::class];'],
            'import of a longer class name' => ['<?php use App\Providers\HorizonServiceProviderX; return [];'],
            'two leading backslashes' => ['<?php return [\\\\App\Providers\HorizonServiceProvider::class];'],
        ];
    }

    #[DataProvider('wholeFullNames')]
    public function test_is_service_provider_registered_accepts_the_full_name_as_a_whole_name(string $providersFile): void
    {
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertTrue(PackageDetector::isServiceProviderRegistered('App\Providers\HorizonServiceProvider', $this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wholeFullNames(): array
    {
        $b = chr(92);

        return [
            'string form' => ["<?php return ['App{$b}Providers{$b}HorizonServiceProvider'];"],
            'double-quoted string with doubled backslashes' => ["<?php return [\"App{$b}{$b}Providers{$b}{$b}HorizonServiceProvider\"];"],
            'leading backslash' => ["<?php return [{$b}App{$b}Providers{$b}HorizonServiceProvider::class];"],
            'followed by ::class' => ["<?php return [App{$b}Providers{$b}HorizonServiceProvider::class];"],
            'followed by a comma' => ["<?php return [App{$b}Providers{$b}HorizonServiceProvider::class, 'x' => new App{$b}Providers{$b}HorizonServiceProvider, 1];"],
            'followed by ]' => ["<?php \$p = [App{$b}Providers{$b}HorizonServiceProvider::class]; return [new App{$b}Providers{$b}HorizonServiceProvider];"],
            'followed by whitespace' => ["<?php return [new App{$b}Providers{$b}HorizonServiceProvider ];"],
            'at the end of the file' => ["<?php return [new App{$b}Providers{$b}HorizonServiceProvider"],
            'different letter case' => ["<?php return [app{$b}providers{$b}horizonserviceprovider::CLASS];"],
            'import of a longer name, registration of the provider' => ["<?php use App{$b}Providers{$b}HorizonServiceProviderX; return [App{$b}Providers{$b}HorizonServiceProvider::class];"],
            'import, short name' => ["<?php use App{$b}Providers{$b}HorizonServiceProvider; return [HorizonServiceProvider::class];"],
        ];
    }

    public function test_is_service_provider_registered_matches_whole_names_when_pcre_fails(): void
    {
        $b = chr(92);
        $this->writeAppFile('bootstrap/providers.php', "<?php return [new App{$b}Providers{$b}HorizonServiceProvider];");

        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $result = PackageDetector::isServiceProviderRegistered('App\Providers\HorizonServiceProvider', $this->testDir);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertTrue($result);
    }

    public function test_is_service_provider_registered_resolves_an_aliased_global_import(): void
    {
        $this->writeAppFile('bootstrap/providers.php', '<?php use H as H2; return [H2::class];');

        $this->assertTrue(PackageDetector::isServiceProviderRegistered('H', $this->testDir));
    }

    #[DataProvider('registrationsInInlineHtml')]
    public function test_is_horizon_configured_ignores_a_registration_in_inline_html(string $providersFile): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertFalse(PackageDetector::isHorizonConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function registrationsInInlineHtml(): array
    {
        $b = chr(92);

        return [
            '// comment ended by a close tag' => ["<?php\n// disabled ?> App{$b}Providers{$b}HorizonServiceProvider::class\n<?php return [App{$b}Providers{$b}AppServiceProvider::class];\n"],
            '# comment ended by a close tag' => ["<?php\n# disabled ?> App{$b}Providers{$b}HorizonServiceProvider::class\n<?php return [App{$b}Providers{$b}AppServiceProvider::class];\n"],
            'no open tag' => ["return [ App{$b}Providers{$b}HorizonServiceProvider::class ];"],
            'no open tag, string form' => ["return [ 'App{$b}Providers{$b}HorizonServiceProvider' ];"],
        ];
    }

    #[DataProvider('registrationsBesideInlineHtml')]
    public function test_is_horizon_configured_accepts_a_registration_beside_inline_html(string $providersFile): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function registrationsBesideInlineHtml(): array
    {
        $b = chr(92);

        return [
            'after inline html' => ["<!-- providers -->\n<?php return [App{$b}Providers{$b}HorizonServiceProvider::class];"],
            'string form after a close tag and inline html' => ["<?php \$x = 1; ?>\nnote\n<?php return ['App{$b}Providers{$b}HorizonServiceProvider'];"],
        ];
    }

    #[DataProvider('registrationsBesideComments')]
    public function test_is_horizon_configured_accepts_a_registration_beside_a_comment(string $providersFile): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function registrationsBesideComments(): array
    {
        return [
            'trailing comment' => [<<<'PHP'
<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\HorizonServiceProvider::class, // horizon
];
PHP],
            'after a string holding //' => [<<<'PHP'
<?php

return [
    'url' => 'http://x//y',
    App\Providers\HorizonServiceProvider::class,
];
PHP],
            'string after a string holding //' => [<<<'PHP'
<?php

return [
    'url' => 'http://x//y',
    'App\Providers\HorizonServiceProvider',
];
PHP],
            'next to an attribute' => [<<<'PHP'
<?php

#[SomeAttribute]
function f() {}

return [
    App\Providers\HorizonServiceProvider::class,
];
PHP],
            'short name next to an attribute in a namespaced file' => [<<<'PHP'
<?php

namespace App\Providers;

#[SomeAttribute]
function f() {}

return [
    HorizonServiceProvider::class,
];
PHP],
            'CRLF line endings' => [str_replace("\n", "\r\n", <<<'PHP'
<?php

return [
    // App\Providers\AppServiceProvider::class,
    App\Providers\HorizonServiceProvider::class,
];
PHP)],
        ];
    }

    public function test_is_service_provider_registered_reads_a_class_constant_with_a_comment_inside(): void
    {
        $this->writeAppFile('bootstrap/providers.php', '<?php namespace P; return [ HorizonServiceProvider:: /* x */ class ];');

        $this->assertTrue(PackageDetector::isServiceProviderRegistered('P\HorizonServiceProvider', $this->testDir));
    }

    public function test_is_service_provider_registered_reads_a_global_class_constant_with_a_comment_inside(): void
    {
        $this->writeAppFile('bootstrap/providers.php', '<?php return [ HorizonServiceProvider /* x */ :: /* y */ class ];');

        $this->assertTrue(PackageDetector::isServiceProviderRegistered('HorizonServiceProvider', $this->testDir));
    }

    public function test_is_service_provider_registered_ignores_a_commented_out_global_provider(): void
    {
        $this->writeAppFile('bootstrap/providers.php', '<?php return [ AppServiceProvider::class, /* HorizonServiceProvider::class */ ];');

        $this->assertFalse(PackageDetector::isServiceProviderRegistered('HorizonServiceProvider', $this->testDir));
    }

    public function test_is_horizon_configured_reads_a_quoted_registration_after_an_apostrophe_in_a_comment(): void
    {
        $this->createInstalledHorizon('App\Providers');

        $b = chr(92).chr(92);
        $this->writeAppFile('config/app.php', <<<PHP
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
        'App{$b}Providers{$b}HorizonServiceProvider',
    ])->toArray(),

];
PHP);

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_service_provider_registered_reads_a_string_after_an_apostrophe_in_a_nowdoc(): void
    {
        $this->writeAppFile('bootstrap/providers.php', <<<'PHP'
<?php

$note = <<<'TXT'
it's here
TXT;

return [
    'HorizonServiceProvider',
];
PHP);

        $this->assertTrue(PackageDetector::isServiceProviderRegistered('HorizonServiceProvider', $this->testDir));
    }

    public function test_is_service_provider_registered_resolves_a_namespace_relative_name_in_the_global_namespace(): void
    {
        $this->writeAppFile('bootstrap/providers.php', '<?php return [ namespace\HorizonServiceProvider::class, ];');

        $this->assertTrue(PackageDetector::isServiceProviderRegistered('HorizonServiceProvider', $this->testDir));
    }

    public function test_is_horizon_configured_resolves_a_namespace_relative_name(): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('bootstrap/providers.php', '<?php namespace App; return [ namespace\Providers\HorizonServiceProvider::class, ];');

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    public function test_is_service_provider_registered_still_reads_strings_when_the_class_constant_scan_fails(): void
    {
        $b = chr(92).chr(92);
        $this->writeAppFile(
            'bootstrap/providers.php',
            "<?php return [ 'App{$b}Providers{$b}HorizonServiceProvider', Other::class ];"
        );

        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $result = PackageDetector::isServiceProviderRegistered('App\Providers\HorizonServiceProvider', $this->testDir);
            $scanFailed = preg_match('/(?<![\w])(\w+)\s*::\s*class\b/i', 'x Other::class') === false;
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertTrue($scanFailed, 'The lowered backtrack limit should make the scan fail');
        $this->assertTrue($result);
    }

    #[DataProvider('horizonProviderFilesForAppProviders')]
    public function test_is_horizon_configured_qualifies_the_provider_with_the_namespace_around_its_class(string $providerFile): void
    {
        $this->createInstalledHorizon('App\Providers');
        $this->writeAppFile('app/Providers/HorizonServiceProvider.php', $providerFile);
        $this->writeAppFile('bootstrap/providers.php', '<?php return [ App\Providers\HorizonServiceProvider::class ];');

        $this->assertTrue(PackageDetector::isHorizonConfigured($this->testDir));
    }

    /**
     * Each file either names App\Providers as its class's namespace or hides the class well
     * enough that the default App\Providers is the best reading.
     *
     * @return array<string, array{string}>
     */
    public static function horizonProviderFilesForAppProviders(): array
    {
        return [
            'empty file' => [''],
            'namespace statement missing its semicolon' => [<<<'PHP'
<?php
namespace App\Providers

use Laravel\Horizon\HorizonApplicationServiceProvider;
class HorizonServiceProvider {}

PHP],
            'unterminated docblock' => [<<<'PHP'
<?php
/**
 * oops
namespace App\Providers;
class HorizonServiceProvider {}

PHP],
            'short open tag' => [<<<'PHP'
<?
namespace App\Providers;
class HorizonServiceProvider {}

PHP],
            'another class declared before it' => [<<<'PHP'
<?php
namespace App\Support;
class Helper {}
namespace App\Providers;
class HorizonServiceProvider {}

PHP],
            'class in the second of two namespaces' => [<<<'PHP'
<?php
namespace App\Support;
function f() {}
namespace App\Providers;
class HorizonServiceProvider {}

PHP],
        ];
    }

    // =================================================================
    // Tests for isServiceProviderRegistered() - which class a name refers to
    // =================================================================

    #[DataProvider('registrationsOfTheProvider')]
    public function test_is_service_provider_registered_accepts_a_reference_to_the_provider(string $providersFile): void
    {
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertTrue(
            PackageDetector::isServiceProviderRegistered('Acme\Billing\InvoiceServiceProvider', $this->testDir)
        );
    }

    #[DataProvider('registrationsOfAnotherClass')]
    public function test_is_service_provider_registered_rejects_a_reference_to_another_class(string $providersFile): void
    {
        $this->writeAppFile('bootstrap/providers.php', $providersFile);

        $this->assertFalse(
            PackageDetector::isServiceProviderRegistered('Acme\Billing\InvoiceServiceProvider', $this->testDir)
        );
    }

    public function test_is_service_provider_registered_reads_imports_in_config_app(): void
    {
        $this->writeAppFile('config/app.php', <<<'PHP'
<?php

use Acme\Billing\InvoiceServiceProvider;

return [
    'providers' => [
        InvoiceServiceProvider::class,
    ],
];
PHP);

        $this->assertTrue(
            PackageDetector::isServiceProviderRegistered('Acme\Billing\InvoiceServiceProvider', $this->testDir)
        );
    }

    public function test_is_service_provider_registered_accepts_a_leading_backslash_on_the_class_it_is_given(): void
    {
        $this->writeAppFile('bootstrap/providers.php', <<<'PHP'
<?php

use Acme\Billing\InvoiceServiceProvider;

return [
    InvoiceServiceProvider::class,
];
PHP);

        $this->assertTrue(
            PackageDetector::isServiceProviderRegistered('\Acme\Billing\InvoiceServiceProvider', $this->testDir)
        );
    }

    public function test_is_service_provider_registered_matches_a_class_in_the_global_namespace_by_name(): void
    {
        $this->registerProviderInBootstrap('App\\Providers\\AppServiceProvider');

        $this->assertFalse(PackageDetector::isServiceProviderRegistered('InvoiceServiceProvider', $this->testDir));

        $this->registerProviderInBootstrap('InvoiceServiceProvider');

        $this->assertTrue(PackageDetector::isServiceProviderRegistered('InvoiceServiceProvider', $this->testDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function registrationsOfTheProvider(): array
    {
        return [
            'fully qualified ::class' => [<<<'PHP'
<?php

return [
    Acme\Billing\InvoiceServiceProvider::class,
];
PHP],
            'fully qualified string' => [<<<'PHP'
<?php

return [
    'Acme\Billing\InvoiceServiceProvider',
];
PHP],
            'leading backslash' => [<<<'PHP'
<?php

return [
    \Acme\Billing\InvoiceServiceProvider::class,
];
PHP],
            'imported' => [<<<'PHP'
<?php

use Acme\Billing\InvoiceServiceProvider;

return [
    InvoiceServiceProvider::class,
];
PHP],
            'imported with a leading backslash' => [<<<'PHP'
<?php

use \Acme\Billing\InvoiceServiceProvider;

return [
    InvoiceServiceProvider::class,
];
PHP],
            'imported under an alias' => [<<<'PHP'
<?php

use Acme\Billing\InvoiceServiceProvider as Invoices;

return [
    Invoices::class,
];
PHP],
            'imported in a comma-separated use' => [<<<'PHP'
<?php

use Acme\Other\Thing, Acme\Billing\InvoiceServiceProvider;

return [
    InvoiceServiceProvider::class,
];
PHP],
            'imported in a group use' => [<<<'PHP'
<?php

use Acme\Billing\{InvoiceServiceProvider, PaymentServiceProvider as Payments};

return [
    InvoiceServiceProvider::class,
];
PHP],
            'imported under an alias in a group use' => [<<<'PHP'
<?php

use Acme\{Other\Thing, Billing\InvoiceServiceProvider as Invoices};

return [
    Invoices::class,
];
PHP],
            'imported with different letter case' => [<<<'PHP'
<?php

use acme\billing\invoiceserviceprovider;

return [
    InvoiceServiceProvider::class,
];
PHP],
            'declared in the same namespace' => [<<<'PHP'
<?php

namespace Acme\Billing;

return [
    InvoiceServiceProvider::class,
];
PHP],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function registrationsOfAnotherClass(): array
    {
        return [
            'same short name, other namespace' => [<<<'PHP'
<?php

return [
    Acme\Support\InvoiceServiceProvider::class,
];
PHP],
            'same short name, other namespace, leading backslash' => [<<<'PHP'
<?php

return [
    \Acme\Support\InvoiceServiceProvider::class,
];
PHP],
            'unqualified without an import' => [<<<'PHP'
<?php

return [
    InvoiceServiceProvider::class,
];
PHP],
            'import of another class with the same short name' => [<<<'PHP'
<?php

use Acme\Support\InvoiceServiceProvider;

return [
    InvoiceServiceProvider::class,
];
PHP],
            'group import of another class with the same short name' => [<<<'PHP'
<?php

use Acme\Support\{InvoiceServiceProvider};

return [
    InvoiceServiceProvider::class,
];
PHP],
            'function import of the short name' => [<<<'PHP'
<?php

use function Acme\Support\InvoiceServiceProvider;

return [
    InvoiceServiceProvider::class,
];
PHP],
            'declared in another namespace' => [<<<'PHP'
<?php

namespace Acme\Support;

return [
    InvoiceServiceProvider::class,
];
PHP],
        ];
    }

    /**
     * Lay down an installed, published Horizon whose provider declares the given namespace.
     */
    private function createInstalledHorizon(string $namespace): void
    {
        $this->createComposerLock(['laravel/horizon']);
        $this->writeAppFile('config/horizon.php', '<?php return [];');
        $this->writeAppFile('app/Providers/HorizonServiceProvider.php', <<<PHP
<?php

namespace {$namespace};

use Laravel\\Horizon\\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
}
PHP);
    }

    private function writeAppFile(string $relativePath, string $content): void
    {
        $path = $this->testDir.'/'.$relativePath;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $content);
    }

    // =================================================================
    // Tests for Caching
    // =================================================================

    public function test_caching_prevents_repeated_file_reads(): void
    {
        $this->createComposerLock(['laravel/nova']);

        // First call - reads file
        $result1 = PackageDetector::hasPackage('laravel/nova', $this->testDir);
        $this->assertTrue($result1);

        // Delete composer.lock to verify it's using cache
        unlink($this->testDir.DIRECTORY_SEPARATOR.'composer.lock');

        // Second call - should use cache, not read file
        $result2 = PackageDetector::hasPackage('laravel/nova', $this->testDir);
        $this->assertTrue($result2);

        // Different package but same lock file - should also use cached lock content
        $result3 = PackageDetector::hasPackage('laravel/telescope', $this->testDir);
        $this->assertFalse($result3);
    }

    public function test_clear_cache_resets_detection_results(): void
    {
        $this->createComposerLock(['laravel/nova']);

        // First detection
        $result1 = PackageDetector::hasNova($this->testDir);
        $this->assertTrue($result1);

        // Change the composer.lock file
        $this->createComposerLock(['laravel/framework']);

        // Before clearing cache - still returns cached result
        $result2 = PackageDetector::hasNova($this->testDir);
        $this->assertTrue($result2);

        // Clear cache
        PackageDetector::clearCache();

        // After clearing cache - reads new file content
        $result3 = PackageDetector::hasNova($this->testDir);
        $this->assertFalse($result3);
    }

    public function test_cache_isolation_between_different_base_paths(): void
    {
        // Create first project with Nova
        $this->createComposerLock(['laravel/nova']);

        // Create second project directory without Nova
        $testDir2 = sys_get_temp_dir().'/shield-ci-package-test-2-'.uniqid();
        mkdir($testDir2);

        $lockContent = <<<JSON
{
    "packages": [
        {
            "name": "laravel/framework",
            "version": "10.0.0"
        }
    ]
}
JSON;
        file_put_contents($testDir2.DIRECTORY_SEPARATOR.'composer.lock', $lockContent);

        // Check both projects
        $hasNovaInProject1 = PackageDetector::hasNova($this->testDir);
        $hasNovaInProject2 = PackageDetector::hasNova($testDir2);

        $this->assertTrue($hasNovaInProject1);
        $this->assertFalse($hasNovaInProject2);

        // Clean up second test directory
        unlink($testDir2.DIRECTORY_SEPARATOR.'composer.lock');
        rmdir($testDir2);
    }

    // =================================================================
    // Tests for Multiple Package Detection
    // =================================================================

    public function test_detects_multiple_packages_correctly(): void
    {
        $this->createComposerLock([
            'laravel/framework',
            'laravel/nova',
            'filamentphp/filament',
            'livewire/livewire',
        ]);

        $this->assertTrue(PackageDetector::hasNova($this->testDir));
        $this->assertTrue(PackageDetector::hasFilament($this->testDir));
        $this->assertTrue(PackageDetector::hasLivewire($this->testDir));
        $this->assertFalse(PackageDetector::hasTelescope($this->testDir));
        $this->assertFalse(PackageDetector::hasSanctum($this->testDir));
    }

    // =================================================================
    // Edge Cases
    // =================================================================

    public function test_handles_composer_lock_with_only_dev_dependencies(): void
    {
        $lockContent = <<<JSON
{
    "packages": [],
    "packages-dev": [
        {
            "name": "laravel/telescope",
            "version": "4.0.0"
        }
    ]
}
JSON;
        file_put_contents($this->testDir.DIRECTORY_SEPARATOR.'composer.lock', $lockContent);

        // Should detect packages in packages-dev too
        $result = PackageDetector::hasTelescope($this->testDir);

        $this->assertTrue($result);
    }

    public function test_handles_package_with_special_characters_in_name(): void
    {
        $this->createComposerLock(['some-vendor/my.special-package_name']);

        $result = PackageDetector::hasPackage('some-vendor/my.special-package_name', $this->testDir);

        $this->assertTrue($result);
    }

    public function test_get_composer_lock_content_handles_unreadable_file(): void
    {
        // Create composer.lock and make it unreadable (lines 480, 482)
        $lockPath = $this->testDir.DIRECTORY_SEPARATOR.'composer.lock';
        file_put_contents($lockPath, '{"packages":[]}');
        chmod($lockPath, 0000);

        // Suppress expected PHP warning from file_get_contents on unreadable file
        $previousHandler = set_error_handler(fn () => true);

        try {
            $result = PackageDetector::hasPackage('laravel/nova', $this->testDir);
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($result);

        // Restore permissions for cleanup
        chmod($lockPath, 0644);
    }

    public function test_does_not_match_substring_of_package_name(): void
    {
        $this->createComposerLock(['my-vendor/laravel-nova-tools']);

        // Should not match because "laravel/nova" is substring, not exact match
        $result = PackageDetector::hasNova($this->testDir);

        $this->assertFalse($result);
    }

    // --- A lock not in Composer's own pretty-printed layout ---

    public function test_detects_package_in_minified_composer_lock(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"laravel/nova","version":"4.0.0"}],"packages-dev":[]}'
        );

        $this->assertTrue(PackageDetector::hasNova($this->testDir));
    }

    public function test_detects_package_whose_slash_is_json_escaped(): void
    {
        // json_encode() without JSON_UNESCAPED_SLASHES writes "laravel\/nova"
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            (string) json_encode(['packages' => [['name' => 'laravel/nova', 'version' => '4.0.0']]])
        );

        $this->assertTrue(PackageDetector::hasNova($this->testDir));
    }

    public function test_detects_package_with_other_whitespace_around_the_colon(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            "{\n\t\"packages\": [\n\t\t{\n\t\t\t\"name\"\t:\n\t\t\t\t\"laravel/nova\"\n\t\t}\n\t]\n}"
        );

        $this->assertTrue(PackageDetector::hasNova($this->testDir));
    }

    public function test_minified_lock_does_not_match_a_longer_package_name(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"laravel/nova-tools","version":"1.0.0"},{"name":"acme/laravel/nova"}]}'
        );

        $this->assertFalse(PackageDetector::hasNova($this->testDir));
    }

    public function test_minified_lock_does_not_count_a_package_only_required_by_another(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"acme/nova-addon","require":{"laravel/nova":"^4.0"}}]}'
        );

        $this->assertFalse(PackageDetector::hasNova($this->testDir));
    }

    public function test_package_name_is_matched_literally_not_as_a_pattern(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"some-vendor/myXspecial"}]}'
        );

        $this->assertFalse(PackageDetector::hasPackage('some-vendor/my.special', $this->testDir));
    }

    public function test_an_author_named_like_the_package_does_not_count_as_installed(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"acme/tool","authors":[{"name":"laravel/nova"}]}]}'
        );

        $this->assertFalse(PackageDetector::hasNova($this->testDir));
    }

    public function test_a_lock_with_a_byte_order_mark_is_still_read_as_json(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            "\xEF\xBB\xBF".'{"packages":[{"name":"laravel/horizon","authors":[{"name":"laravel/nova"}]}]}'
        );

        $this->assertTrue(PackageDetector::hasHorizon($this->testDir));
        $this->assertFalse(PackageDetector::hasNova($this->testDir));
    }

    public function test_a_lock_with_an_invalid_utf8_byte_is_still_read_as_json(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"laravel/horizon","description":"caf'."\xE9".'","authors":[{"name":"laravel/nova"}]}]}'
        );

        $this->assertTrue(PackageDetector::hasHorizon($this->testDir));
        $this->assertFalse(PackageDetector::hasNova($this->testDir));
    }

    public function test_detects_package_whose_name_is_unicode_escaped(): void
    {
        // chr(92) is the backslash: the name is "laravel", backslash, "u002fnova", JSON's escape for "/"
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"laravel'.chr(92).'u002fnova"}]}'
        );

        $this->assertTrue(PackageDetector::hasNova($this->testDir));
    }

    public function test_entries_without_a_string_name_are_ignored(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":"laravel/nova","packages-dev":["laravel/nova",{"name":["laravel/nova"]},{"name":"laravel/nova"}]}'
        );

        $this->assertTrue(PackageDetector::hasNova($this->testDir));
        $this->assertFalse(PackageDetector::hasTelescope($this->testDir));
    }

    public function test_a_lock_left_with_merge_conflict_markers_still_answers(): void
    {
        file_put_contents($this->testDir.DIRECTORY_SEPARATOR.'composer.lock', <<<'LOCK'
{
    "packages": [
<<<<<<< HEAD
        {"name":"laravel/nova","version":"4.0.0"},
=======
        {"name": "laravel/nova", "version": "4.1.0"},
>>>>>>> feature
        {
            "name": "laravel/horizon"
        }
    ]
}
LOCK);

        $this->assertTrue(PackageDetector::hasNova($this->testDir));
        $this->assertTrue(PackageDetector::hasHorizon($this->testDir));
        $this->assertFalse(PackageDetector::hasSanctum($this->testDir));
    }

    public function test_a_lock_that_does_not_decode_still_accepts_an_escaped_slash(): void
    {
        // chr(92) is the backslash: "laravel\/nova", then a stray conflict marker
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"laravel'.chr(92).'/nova"}]}'."\n>>>>>>> feature\n"
        );

        $this->assertTrue(PackageDetector::hasNova($this->testDir));
        $this->assertFalse(PackageDetector::hasPackage('laravel/nov', $this->testDir));
    }

    public function test_a_lock_that_does_not_decode_matches_the_name_literally(): void
    {
        file_put_contents(
            $this->testDir.DIRECTORY_SEPARATOR.'composer.lock',
            '{"packages":[{"name":"some-vendor/myXspecial"}]}'."\n>>>>>>> feature\n"
        );

        $this->assertFalse(PackageDetector::hasPackage('some-vendor/my.special', $this->testDir));
    }

    // --- Reaching the parse failures panel provider discovery would otherwise discard ---


    /**
     * The Filament panel scan now lives on FilamentPanelDetector; what is left here is a
     * deprecated delegate kept so released callers keep working. This pins the delegate to the
     * instance it forwards to rather than restating the scan, which FilamentPanelDetectorTest
     * covers -- if the two ever disagree, the deprecation has become a behaviour change.
     */
    public function test_the_deprecated_is_filament_configured_matches_the_instance_it_delegates_to(): void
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

        $this->assertSame(
            (new FilamentPanelDetector(new AstParser()))->isConfigured($this->testDir),
            PackageDetector::isFilamentConfigured($this->testDir)
        );
        $this->assertTrue(PackageDetector::isFilamentConfigured($this->testDir));
    }

    // =================================================================
    // Tests for installedVersion()
    // =================================================================

    private function writeLock(string $content): void
    {
        file_put_contents($this->testDir.DIRECTORY_SEPARATOR.'composer.lock', $content);
    }

    public function test_installed_version_reads_a_pretty_printed_lock(): void
    {
        $this->createComposerLock(['laravel/nova', 'symfony/console']);

        $this->assertSame('1.0.0', PackageDetector::installedVersion('laravel/nova', $this->testDir));
    }

    public function test_installed_version_returns_the_version_exactly_as_written(): void
    {
        $this->writeLock(<<<'JSON'
{
    "packages": [
        {
            "name": "laravel/framework",
            "version": "v10.48.4"
        },
        {
            "name": "acme/tool",
            "version": "dev-main"
        }
    ]
}
JSON);

        $this->assertSame('v10.48.4', PackageDetector::installedVersion('laravel/framework', $this->testDir));
        $this->assertSame('dev-main', PackageDetector::installedVersion('acme/tool', $this->testDir));
    }

    public function test_installed_version_reads_a_minified_lock(): void
    {
        $this->writeLock('{"packages":[{"name":"laravel/nova","version":"4.32.1"}],"packages-dev":[]}');

        $this->assertSame('4.32.1', PackageDetector::installedVersion('laravel/nova', $this->testDir));
    }

    public function test_installed_version_reads_packages_dev(): void
    {
        $this->writeLock('{"packages":[],"packages-dev":[{"name":"laravel/telescope","version":"v5.2.0"}]}');

        $this->assertSame('v5.2.0', PackageDetector::installedVersion('laravel/telescope', $this->testDir));
    }

    public function test_installed_version_keeps_the_first_entry_for_a_name_listed_twice(): void
    {
        $this->writeLock(
            '{"packages":[{"name":"laravel/nova","version":"4.0.0"}],'
            .'"packages-dev":[{"name":"laravel/nova","version":"5.0.0"}]}'
        );

        $this->assertSame('4.0.0', PackageDetector::installedVersion('laravel/nova', $this->testDir));
    }

    public function test_installed_version_returns_null_for_a_package_not_in_the_lock(): void
    {
        $this->createComposerLock(['laravel/framework']);

        $this->assertNull(PackageDetector::installedVersion('laravel/nova', $this->testDir));
    }

    public function test_installed_version_matches_the_name_case_sensitively(): void
    {
        $this->createComposerLock(['laravel/nova']);

        $this->assertNull(PackageDetector::installedVersion('Laravel/Nova', $this->testDir));
        $this->assertFalse(PackageDetector::hasPackage('Laravel/Nova', $this->testDir));
    }

    public function test_installed_version_returns_null_without_a_lock(): void
    {
        $this->assertNull(PackageDetector::installedVersion('laravel/nova', $this->testDir));
    }

    public function test_installed_version_returns_null_for_an_unreadable_lock(): void
    {
        $lockPath = $this->testDir.DIRECTORY_SEPARATOR.'composer.lock';
        file_put_contents($lockPath, '{"packages":[{"name":"laravel/nova","version":"4.0.0"}]}');
        chmod($lockPath, 0000);

        set_error_handler(fn () => true);

        try {
            $version = PackageDetector::installedVersion('laravel/nova', $this->testDir);
        } finally {
            restore_error_handler();
            chmod($lockPath, 0644);
        }

        $this->assertNull($version);
    }

    public function test_installed_version_returns_null_for_a_lock_that_does_not_decode(): void
    {
        // The text fallback hasPackage() uses can say a name is there, but not which of the
        // two conflicting versions is the one installed.
        $this->writeLock(<<<'LOCK'
{
    "packages": [
<<<<<<< HEAD
        {"name":"laravel/nova","version":"4.0.0"},
=======
        {"name": "laravel/nova", "version": "4.1.0"},
>>>>>>> feature
    ]
}
LOCK);

        $this->assertNull(PackageDetector::installedVersion('laravel/nova', $this->testDir));
        $this->assertTrue(PackageDetector::hasPackage('laravel/nova', $this->testDir));
    }

    public function test_installed_version_returns_null_for_an_entry_without_a_string_version(): void
    {
        $this->writeLock(
            '{"packages":[{"name":"laravel/nova"},{"name":"laravel/horizon","version":5},'
            .'{"name":"laravel/sanctum","version":null}]}'
        );

        foreach (['laravel/nova', 'laravel/horizon', 'laravel/sanctum'] as $package) {
            $this->assertNull(PackageDetector::installedVersion($package, $this->testDir), $package);
            // Still installed: a lock entry with a name is a package whatever else it lacks.
            $this->assertTrue(PackageDetector::hasPackage($package, $this->testDir), $package);
        }
    }

    public function test_installed_version_agrees_with_has_package(): void
    {
        $this->writeLock(
            '{"packages":[{"name":"laravel/nova","version":"4.0.0"},{"name":"acme/tool","version":"dev-main"}],'
            .'"packages-dev":[{"name":"laravel/telescope","version":"v5.0.0"}]}'
        );

        foreach (['laravel/nova', 'acme/tool', 'laravel/telescope', 'laravel/horizon', 'laravel/nov', 'LARAVEL/NOVA'] as $package) {
            $this->assertSame(
                PackageDetector::hasPackage($package, $this->testDir),
                PackageDetector::installedVersion($package, $this->testDir) !== null,
                $package
            );
        }
    }

    public function test_installed_version_answers_from_the_cache_until_it_is_cleared(): void
    {
        $this->createComposerLock(['laravel/nova']);

        $this->assertSame('1.0.0', PackageDetector::installedVersion('laravel/nova', $this->testDir));

        unlink($this->testDir.DIRECTORY_SEPARATOR.'composer.lock');

        $this->assertSame('1.0.0', PackageDetector::installedVersion('laravel/nova', $this->testDir));
        $this->assertNull(PackageDetector::installedVersion('laravel/telescope', $this->testDir));

        PackageDetector::clearCache();

        $this->assertNull(PackageDetector::installedVersion('laravel/nova', $this->testDir));
    }

    public function test_installed_version_shares_the_lock_has_package_decoded(): void
    {
        $this->createComposerLock(['laravel/nova']);

        $this->assertTrue(PackageDetector::hasNova($this->testDir));

        unlink($this->testDir.DIRECTORY_SEPARATOR.'composer.lock');

        $this->assertSame('1.0.0', PackageDetector::installedVersion('laravel/nova', $this->testDir));
    }

    // =================================================================
    // Files it may not read (#124, #137)
    // =================================================================

    /**
     * A base path outside open_basedir is one the detector cannot read: every call answers as
     * it does for a missing composer.lock or provider file, instead of letting the refusal reach
     * a host handler that throws on warnings (#124). The same application inside open_basedir
     * still answers true.
     */
    public function test_detectors_answer_false_for_a_base_outside_open_basedir(): void
    {
        $root = $this->makeOpenBasedirFixture(self::configuredApplication('in/') + self::configuredApplication('out/'));

        try {
            $cases = [];
            $expected = [];

            foreach (['in' => 'true', 'out' => 'false'] as $side => $answer) {
                foreach (self::detectorCalls(var_export($root . '/' . $side, true)) as $call => $expression) {
                    $cases[$side . '-' . $call] = $expression;
                    $expected[$side . '-' . $call] = $answer;
                }
            }

            $expected['(printed)'] = '';

            foreach (['laravel', 'strict'] as $handler) {
                $this->assertSame($expected, $this->evaluateUnderOpenBasedir($cases, $handler, [$root . '/in']), $handler);
            }
        } finally {
            PackageDetector::clearCache();
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * A file inside an allowed base that links out of open_basedir reads as missing (#124):
     * the lock, bootstrap/providers.php, config/horizon.php and the Horizon provider each answer
     * false under a handler that throws on every warning, where the same application with real
     * files answers true.
     */
    public function test_detectors_answer_false_for_a_file_linking_out_of_open_basedir(): void
    {
        $linked = [
            'lock' => 'composer.lock',
            'providers' => 'bootstrap/providers.php',
            'horizon-config' => 'config/horizon.php',
            'horizon-provider' => 'app/Providers/HorizonServiceProvider.php',
        ];
        $files = self::configuredApplication('out/') + self::configuredApplication('in/control/');

        foreach (array_keys($linked) as $base) {
            $files += self::configuredApplication('in/' . $base . '/');
        }

        foreach ($linked as $base => $file) {
            unset($files['in/' . $base . '/' . $file]);
        }

        $root = $this->makeOpenBasedirFixture($files);

        try {
            foreach ($linked as $base => $file) {
                $link = $root . '/in/' . $base . '/' . $file;
                is_dir(dirname($link)) || mkdir(dirname($link), 0777, true);
                $this->assertTrue(symlink($root . '/out/' . $file, $link));
            }

            $d = '\\' . PackageDetector::class . '::';
            $horizon = var_export('App\Providers\HorizonServiceProvider', true);
            $cases = [];

            foreach (['control', ...array_keys($linked)] as $base) {
                $path = var_export($root . '/in/' . $base, true);
                $cases += [
                    $base . '-hasPackage' => "{$d}hasPackage('laravel/nova', {$path})",
                    $base . '-isServiceProviderRegistered' => "{$d}isServiceProviderRegistered({$horizon}, {$path})",
                    $base . '-isHorizonConfigured' => "{$d}isHorizonConfigured({$path})",
                ];
            }

            $this->assertSame([
                'control-hasPackage' => 'true',
                'control-isServiceProviderRegistered' => 'true',
                'control-isHorizonConfigured' => 'true',
                'lock-hasPackage' => 'false',
                'lock-isServiceProviderRegistered' => 'true',
                'lock-isHorizonConfigured' => 'false',
                'providers-hasPackage' => 'true',
                'providers-isServiceProviderRegistered' => 'false',
                'providers-isHorizonConfigured' => 'false',
                'horizon-config-hasPackage' => 'true',
                'horizon-config-isServiceProviderRegistered' => 'true',
                'horizon-config-isHorizonConfigured' => 'false',
                'horizon-provider-hasPackage' => 'true',
                'horizon-provider-isServiceProviderRegistered' => 'true',
                'horizon-provider-isHorizonConfigured' => 'false',
                '(printed)' => '',
            ], $this->evaluateUnderOpenBasedir($cases, 'strict', [$root . '/in']));
        } finally {
            PackageDetector::clearCache();
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * An unreadable composer.lock or bootstrap/providers.php reads as missing under a host
     * handler that throws on every warning (#137); made readable again, each answers true.
     */
    public function test_detectors_answer_false_for_an_unreadable_lock_or_providers_file(): void
    {
        $this->skipWhenRoot();
        $this->createComposerLock(['laravel/nova']);
        $this->registerProviderInBootstrap('App\Providers\HorizonServiceProvider');
        $lock = $this->testDir . '/composer.lock';
        $providers = $this->testDir . '/bootstrap/providers.php';

        try {
            chmod($lock, 0000);
            chmod($providers, 0000);

            $answers = [
                'hasNova' => $this->strictAnswer(fn (): bool => PackageDetector::hasNova($this->testDir)),
                'isServiceProviderRegistered' => $this->strictAnswer(fn (): bool => PackageDetector::isServiceProviderRegistered('App\Providers\HorizonServiceProvider', $this->testDir)),
            ];
        } finally {
            chmod($lock, 0644);
            chmod($providers, 0644);
            PackageDetector::clearCache();
        }

        $this->assertSame(['hasNova' => false, 'isServiceProviderRegistered' => false], $answers);
        $this->assertTrue(PackageDetector::hasNova($this->testDir));
        $this->assertTrue(PackageDetector::isServiceProviderRegistered('App\Providers\HorizonServiceProvider', $this->testDir));
    }

    /**
     * A Horizon provider file that exists but cannot be read still counts as there, and its
     * class falls back to the default App\Providers\HorizonServiceProvider (#137): registered
     * under that name, Horizon is configured; registered under a custom namespace, which only
     * reading the file could reveal, it is not. Readable, the custom namespace is found.
     */
    public function test_is_horizon_configured_keeps_the_default_class_for_an_unreadable_provider(): void
    {
        $this->skipWhenRoot();
        $this->createComposerLock(['laravel/horizon']);
        mkdir($this->testDir . '/config');
        file_put_contents($this->testDir . '/config/horizon.php', "<?php\nreturn [];\n");
        mkdir($this->testDir . '/app/Providers', 0755, true);
        $provider = $this->testDir . '/app/Providers/HorizonServiceProvider.php';
        file_put_contents($provider, "<?php\nnamespace Custom\\Providers;\nclass HorizonServiceProvider {}\n");
        $configured = fn (): bool => PackageDetector::isHorizonConfigured($this->testDir);

        try {
            chmod($provider, 0000);

            $this->registerProviderInBootstrap('App\Providers\HorizonServiceProvider');
            $default = $this->strictAnswer($configured);

            $this->registerProviderInBootstrap('Custom\Providers\HorizonServiceProvider');
            $custom = $this->strictAnswer($configured);
        } finally {
            chmod($provider, 0644);
            PackageDetector::clearCache();
        }

        $this->assertTrue($default);
        $this->assertFalse($custom);
        $this->assertTrue($configured());
    }

    /**
     * A directory where composer.lock, bootstrap/providers.php or config/app.php should be
     * reads as missing under a host handler that throws on every warning (#137). A
     * bootstrap/providers.php directory still falls through to config/app.php.
     */
    public function test_detectors_answer_as_missing_for_a_directory_in_place_of_a_file(): void
    {
        $bootstrap = $this->testDir.'/bootstrap-dir';
        $config = $this->testDir.'/config-dir';
        mkdir($this->testDir.'/composer.lock');
        mkdir($bootstrap.'/bootstrap/providers.php', 0755, true);
        mkdir($config.'/config/app.php', 0755, true);
        $registered = static fn (string $base): \Closure => static fn (): bool => PackageDetector::isServiceProviderRegistered('App\Providers\HorizonServiceProvider', $base);

        $answers = [
            'hasNova' => $this->strictAnswer(fn (): bool => PackageDetector::hasNova($this->testDir)),
            'bootstrap/providers.php' => $this->strictAnswer($registered($bootstrap)),
            'config/app.php' => $this->strictAnswer($registered($config)),
        ];

        $this->assertSame(['hasNova' => false, 'bootstrap/providers.php' => false, 'config/app.php' => false], $answers);

        // A bootstrap/providers.php directory falls through to config/app.php
        mkdir($bootstrap.'/config');
        file_put_contents($bootstrap.'/config/app.php', "<?php\n\nreturn ['providers' => [App\\Providers\\HorizonServiceProvider::class]];\n");

        $this->assertTrue($this->strictAnswer($registered($bootstrap)));
    }

    /**
     * A FIFO where composer.lock, bootstrap/providers.php or the Horizon provider should be is
     * not a file anyone can read, and is answered as one at once rather than blocking on a
     * writer that never comes (#137). The Horizon provider still counts as there and falls
     * back to the default class. Run in a child with a deadline, so a regression fails the
     * test instead of hanging the suite.
     */
    public function test_detectors_answer_at_once_for_a_fifo_in_place_of_a_file(): void
    {
        if (! function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available');
        }

        $fifos = [
            'lock' => 'composer.lock',
            'providers' => 'bootstrap/providers.php',
            'horizon-provider' => 'app/Providers/HorizonServiceProvider.php',
        ];
        $files = [];

        foreach ($fifos as $base => $file) {
            $files += self::configuredApplication($base.'/');
            unset($files[$base.'/'.$file]);
        }

        $root = $this->makeOpenBasedirFixture($files);

        try {
            foreach ($fifos as $base => $file) {
                $fifo = $root.'/'.$base.'/'.$file;
                is_dir(dirname($fifo)) || mkdir(dirname($fifo), 0777, true);
                $this->assertTrue(posix_mkfifo($fifo, 0644));
            }

            $d = '\\'.PackageDetector::class.'::';
            $horizon = var_export('App\Providers\HorizonServiceProvider', true);

            $this->assertSame([
                'lock-hasHorizon' => 'false',
                'providers-isServiceProviderRegistered' => 'false',
                'horizon-provider-isHorizonConfigured' => 'true',
                '(printed)' => '',
            ], $this->evaluateUnderOpenBasedir([
                'lock-hasHorizon' => "{$d}hasHorizon(".var_export($root.'/lock', true).')',
                'providers-isServiceProviderRegistered' => "{$d}isServiceProviderRegistered({$horizon}, ".var_export($root.'/providers', true).')',
                'horizon-provider-isHorizonConfigured' => "{$d}isHorizonConfigured(".var_export($root.'/horizon-provider', true).')',
            ], 'strict', [$root]));
        } finally {
            PackageDetector::clearCache();
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * What $call answers under a host handler that throws on every warning, or 'threw: ' and
     * the message, so one call that throws does not hide what the next one answers.
     *
     * @param  \Closure(): bool  $call
     */
    private function strictAnswer(\Closure $call): bool|string
    {
        try {
            return $this->underStrictHandlerWithRefusedReads($call);
        } catch (\ErrorException $e) {
            return 'threw: '.$e->getMessage();
        }
    }

    private function skipWhenRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads a file whatever its permissions');
        }
    }

    /**
     * Each detector call asked of the base at $path, as an expression the open_basedir child
     * evaluates.
     *
     * @return array<string, string>
     */
    private static function detectorCalls(string $path): array
    {
        $d = '\\' . PackageDetector::class . '::';
        $horizon = var_export('App\Providers\HorizonServiceProvider', true);

        return [
            'isServiceProviderRegistered' => "{$d}isServiceProviderRegistered({$horizon}, {$path})",
            'hasPackage' => "{$d}hasPackage('laravel/nova', {$path})",
            'hasNova' => "{$d}hasNova({$path})",
            'hasHorizon' => "{$d}hasHorizon({$path})",
            'isHorizonConfigured' => "{$d}isHorizonConfigured({$path})",
            'isFilamentConfigured' => "{$d}isFilamentConfigured({$path})",
        ];
    }
}
