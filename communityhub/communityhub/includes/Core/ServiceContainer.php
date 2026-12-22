<?php
/**
 * CommunityHub — Service container.
 *
 * Minimal lazy factory registry (TECHNICAL_ARCHITECTURE.md §6): constructors
 * receive dependencies explicitly, factories are lazy, and singletons resolve
 * once per request. No external DI library, no service locators inside
 * business logic.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

defined( 'ABSPATH' ) || exit;

final class ServiceContainer {

	/**
	 * Registered factories, keyed by service id.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = array();

	/**
	 * Resolved singletons, keyed by service id.
	 *
	 * @var array<string, object>
	 */
	private array $instances = array();

	/**
	 * Ids registered as singletons (resolved once and cached).
	 *
	 * @var array<string, bool>
	 */
	private array $shared = array();

	/**
	 * Register a transient factory: a new instance is produced on every get().
	 *
	 * @param string   $id      Service id (usually a class name).
	 * @param callable $factory Factory receiving the container as argument.
	 * @return void
	 */
	public function register( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Register a shared factory: the instance resolves lazily exactly once.
	 *
	 * @param string   $id      Service id (usually a class name).
	 * @param callable $factory Factory receiving the container as argument.
	 * @return void
	 */
	public function singleton( string $id, callable $factory ): void {
		$this->shared[ $id ] = true;
		$this->register( $id, $factory );
	}

	/**
	 * Whether a factory is registered for the id.
	 *
	 * @param string $id Service id.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Resolve a service through its factory.
	 *
	 * @param string $id Service id.
	 * @return object The resolved instance.
	 * @throws \RuntimeException When no factory is registered for the id.
	 */
	public function get( string $id ): object {
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \RuntimeException( sprintf( 'CommunityHub service "%s" is not registered.', $id ) );
		}

		$instance = ( $this->factories[ $id ] )( $this );

		if ( ! is_object( $instance ) ) {
			throw new \RuntimeException( sprintf( 'CommunityHub service "%s" factory did not return an object.', $id ) );
		}

		if ( ! empty( $this->shared[ $id ] ) ) {
			$this->instances[ $id ] = $instance;
		}

		return $instance;
	}
}
