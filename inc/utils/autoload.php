<?php
/**
 * Class autoloader
 *
 * @package Compro
 */

namespace Compro\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Autoload classes based on namespace and file structure.
 *
 * @param string $class_name Fully qualified class name being loaded.
 * @return void
 */
function autoloader( string $class_name ) {
	$class_name_parts = explode( '\\', $class_name );

	if ( 'Compro' !== $class_name_parts[0] ) {
		return;
	}

	$base_path = dirname( __DIR__ );
	$file_path = '';
	$directory = '';
	$file_requested = str_replace( '_', '-', strtolower( $class_name_parts[ count( $class_name_parts ) - 1 ] ) );

	switch ( strtolower( $class_name_parts[1] ) ) {
		case 'classes':
			$prefix    = 'class-';
			$directory = 'classes';
			
			// Handle subdirectories dynamically (when there are 4+ parts like Compro\Classes\Subdirectory\Class_Name)
			if ( count( $class_name_parts ) >= 4 ) {
				// Extract all middle parts (between 'Classes' and the final class name)
				$subdirectory_parts = array_slice( $class_name_parts, 2, -1 );
				$subdirectories     = array();
				
				foreach ( $subdirectory_parts as $part ) {
					$subdirectories[] = strtolower( str_replace( '_', '-', $part ) );
				}
				
				// Build the full directory path
				if ( ! empty( $subdirectories ) ) {
					$directory = 'classes/' . implode( '/', $subdirectories );
				}
			}
			break;
		case 'traits':
			$prefix    = 'trait-';
			$directory = 'traits';

			// Subdirectories, e.g. Compro\Traits\Stories\Trait_Name -> traits/stories/.
			if ( count( $class_name_parts ) >= 4 ) {
				$subdirectories = array_map(
					function ( $part ) {
						return strtolower( str_replace( '_', '-', $part ) );
					},
					array_slice( $class_name_parts, 2, -1 )
				);
				$directory     .= '/' . implode( '/', $subdirectories );
			}
			break;
		default:
			break;
	}

	$file_name = $prefix . $file_requested . '.php';
	$file_path = sprintf( '%s/%s/%s', untrailingslashit( $base_path ), $directory, $file_name );

	if ( file_exists( $file_path ) ) {
		require_once $file_path; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
	}

}

spl_autoload_register( __NAMESPACE__ . '\autoloader' );

