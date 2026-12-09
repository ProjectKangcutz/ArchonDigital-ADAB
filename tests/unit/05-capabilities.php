<?php
/**
 * Capabilities: granted to administrator, denied to anonymous users,
 * checked via current_user_can() (never role names).
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Security\Capabilities;

$runner->suite( '05 Capabilities' );

$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
$runner->assert( ! empty( $admins ), 'an administrator user exists for the check' );

if ( $admins ) {
	wp_set_current_user( $admins[0]->ID );
	foreach ( Capabilities::all() as $cap ) {
		$runner->assert( current_user_can( $cap ), "administrator can({$cap})" );
	}

	// Prove registration (re)grants: remove one cap, re-register, verify.
	$role = get_role( 'administrator' );
	$role->remove_cap( Capabilities::VIEW_LOGS );
	$runner->assert( ! $role->has_cap( Capabilities::VIEW_LOGS ), 'cap removed for grant-proof' );
	Capabilities::register();
	$runner->assert( $role->has_cap( Capabilities::VIEW_LOGS ), 'Capabilities::register() grants cap to administrator' );
}

wp_set_current_user( 0 );
foreach ( Capabilities::all() as $cap ) {
	$runner->assert( ! current_user_can( $cap ), "anonymous denied ({$cap})" );
}
$runner->assert( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ), 'Capabilities::can() false for anonymous' );
