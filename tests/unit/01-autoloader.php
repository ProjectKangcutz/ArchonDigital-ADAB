<?php
/**
 * FND-003: autoloader resolves every plugin class by namespace path.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

$runner->suite( '01 Autoloader (FND-003)' );

$exceptions = array(
	'ArchonDigital\\AutoBlog\\Security\\SecretUnavailableException',
	'ArchonDigital\\AutoBlog\\Security\\SecretDecryptionException',
);

foreach ( $exceptions as $exception_class ) {
	$runner->assert( class_exists( $exception_class ), "direct autoload class_exists({$exception_class})" );
}

$classes = array(
	'ArchonDigital\\AutoBlog\\Autoloader',
	'ArchonDigital\\AutoBlog\\Core\\Plugin',
	'ArchonDigital\\AutoBlog\\Core\\Activator',
	'ArchonDigital\\AutoBlog\\Database\\Database',
	'ArchonDigital\\AutoBlog\\Database\\Installer',
	'ArchonDigital\\AutoBlog\\Database\\MigrationManager',
	'ArchonDigital\\AutoBlog\\Security\\Capabilities',
	'ArchonDigital\\AutoBlog\\Security\\SecretManager',
	'ArchonDigital\\AutoBlog\\Features\\FeatureManager',
	'ArchonDigital\\AutoBlog\\License\\LicenseStatus',
	'ArchonDigital\\AutoBlog\\License\\LicenseRepository',
	'ArchonDigital\\AutoBlog\\License\\LicenseSignatureVerifier',
	'ArchonDigital\\AutoBlog\\License\\EntitlementResolver',
	'ArchonDigital\\AutoBlog\\License\\LicenseManager',
	'ArchonDigital\\AutoBlog\\License\\LicenseCronScheduler',
	'ArchonDigital\\AutoBlog\\License\\UpdateGuard',
	'ArchonDigital\\AutoBlog\\License\\FreemiusBootstrap',
	'ArchonDigital\\AutoBlog\\License\\Providers\\ArchonDigitalLicenseProvider',
	'ArchonDigital\\AutoBlog\\License\\Providers\\FreemiusLicenseProvider',
	'ArchonDigital\\AutoBlog\\License\\Providers\\WooCommerceLicenseProvider',
	'ArchonDigital\\AutoBlog\\Admin\\Admin',
	'ArchonDigital\\AutoBlog\\Admin\\Dashboard',
	'ArchonDigital\\AutoBlog\\Admin\\LicensePage',
	'ArchonDigital\\AutoBlog\\Logging\\Logger',
);

foreach ( $classes as $class ) {
	$runner->assert( class_exists( $class ), "class_exists({$class})" );
}

$runner->assert(
	interface_exists( 'ArchonDigital\\AutoBlog\\License\\Contracts\\LicenseProviderInterface' ),
	'interface_exists(ArchonDigital\\AutoBlog\\License\\Contracts\\LicenseProviderInterface)'
);

// Unknown class in our prefix must be ignored quietly (no fatal).
try {
	\ArchonDigital\AutoBlog\Autoloader::autoload( 'ArchonDigital\\AutoBlog\\Nope\\Missing' );
	$runner->assert( true, 'autoload() ignores unknown classes without fatal' );
} catch ( Throwable $e ) {
	$runner->assert( false, 'autoload() ignores unknown classes without fatal' );
}

// Foreign namespace must be ignored.
try {
	\ArchonDigital\AutoBlog\Autoloader::autoload( 'SomeOther\\Thing' );
	$runner->assert( true, 'autoload() ignores foreign namespaces' );
} catch ( Throwable $e ) {
	$runner->assert( false, 'autoload() ignores foreign namespaces' );
}
