<?php
/**
 * CommunityHub — Kernel.
 *
 * Ordered module registry (TECHNICAL_ARCHITECTURE.md §5): every module
 * registers its factories first, then every module boots; activation and
 * deactivation fan out to the modules' static methods in dependency and
 * reverse order respectively.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

defined( 'ABSPATH' ) || exit;

final class Kernel {

	/**
	 * Shared service container handed to every module's register() call.
	 *
	 * @var ServiceContainer
	 */
	private ServiceContainer $container;

	/**
	 * Modules in dependency order (registration order).
	 *
	 * @var list<ModuleInterface>
	 */
	private array $modules = array();

	/**
	 * Whether the run() passes have already executed.
	 *
	 * @var bool
	 */
	private bool $ran = false;

	/**
	 * Constructor.
	 *
	 * @param ServiceContainer $container Shared service container.
	 */
	public function __construct( ServiceContainer $container ) {
		$this->container = $container;
	}

	/**
	 * Append a module to the registry in dependency order.
	 *
	 * @param ModuleInterface $module Module to register.
	 * @return void
	 */
	public function register_module( ModuleInterface $module ): void {
		$this->modules[] = $module;
	}

	/**
	 * Run the registration pass and the boot pass over all modules.
	 *
	 * @return void
	 */
	public function run(): void {
		if ( $this->ran ) {
			return;
		}

		foreach ( $this->modules as $module ) {
			$module->register( $this->container );
		}

		foreach ( $this->modules as $module ) {
			$module->boot();
		}

		$this->ran = true;
	}

	/**
	 * Fan out activation to all modules in dependency order.
	 *
	 * @return void
	 */
	public function activate_modules(): void {
		foreach ( $this->modules as $module ) {
			$module::activate();
		}
	}

	/**
	 * Fan out deactivation to all modules in reverse dependency order.
	 *
	 * @return void
	 */
	public function deactivate_modules(): void {
		foreach ( array_reverse( $this->modules ) as $module ) {
			$module::deactivate();
		}
	}

	/**
	 * The registered modules, in dependency order.
	 *
	 * @return list<ModuleInterface>
	 */
	public function modules(): array {
		return $this->modules;
	}
}
