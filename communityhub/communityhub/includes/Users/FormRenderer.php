<?php
/**
 * CommunityHub — Auth form renderer.
 *
 * Escaped server-rendered form partials shared by the virtual auth pages
 * (PHASE_02) and the PHASE_05 form blocks. Partials live under
 * includes/Frontend/templates/ per the module templating convention
 * (TECHNICAL_ARCHITECTURE.md §13) and are theme-overridable through the
 * `communityhub/template_path` filter. Every value is escaped here; partial
 * templates additionally escape on output (defense in depth).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Users;

defined( 'ABSPATH' ) || exit;

final class FormRenderer {

        /**
         * Render one template partial with a context array. The path filter
         * lets themes and starter templates relocate the whole template
         * directory. Modules ship their own template directories
         * (TECHNICAL_ARCHITECTURE.md §13); the optional base dir parameter
         * points the resolution at them while keeping the same override filters.
         *
         * @param string               $template Template file name (e.g. login-form.php).
         * @param array<string, mixed> $context  Context extracted into variables.
         * @param string               $base_dir Optional module template directory; defaults to the frontend directory.
         * @return void
         */
        public function render( string $template, array $context = array(), string $base_dir = '' ): void {
                $default_dir = '' !== $base_dir ? $base_dir : COMMUNITYHUB_PLUGIN_DIR . 'includes/Frontend/templates/';
                $dir         = (string) apply_filters( 'communityhub/template_path', $default_dir );
                $file        = rtrim( $dir, '/' ) . '/' . str_replace( array( '..', "\0" ), '', $template );

                /**
                 * Filters the resolved absolute path of a module template.
                 *
                 * @param string $file     Absolute path of the template file.
                 * @param string $template Template file name.
                 * @param array<string, mixed> $context Template context.
                 */
                $file = (string) apply_filters( 'communityhub/template_file', $file, $template, $context );

                if ( ! is_readable( $file ) ) {
                        return;
                }

                // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- bounded template context for view files only; every variable is escaped inside the template.
                extract( $context, EXTR_SKIP );

                include $file;
        }

        /**
         * The shared hidden fields every auth form posts back with itself:
         * nonce, honeypot (name never hinted) and the time-trap render stamp.
         *
         * @param string $action Named action slug of the form.
         * @return void
         */
        public function hidden_fields( string $action ): void {
                ?>
                <input type="hidden" name="communityhub_auth_action" value="<?php echo esc_attr( $action ); ?>" />
                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'communityhub_auth' ) ); ?>" />
                <input type="hidden" name="<?php echo esc_attr( AuthService::TIME_TRAP_FIELD ); ?>" value="<?php echo esc_attr( (string) time() ); ?>" />
                <div class="communityhub-hp-field" aria-hidden="true">
                        <label class="communityhub-hp-label"><?php esc_html_e( 'Leave this field empty', 'communityhub' ); ?></label>
                        <input type="text" name="<?php echo esc_attr( AuthService::HONEYPOT_FIELD ); ?>" value="" tabindex="-1" autocomplete="off" />
                </div>
                <?php
        }

        /**
         * Render an escaped status notice (success or error) for the no-JS
         * form flow.
         *
         * @param string $message Message text (plain).
         * @param string $type    'success' | 'error'.
         * @return void
         */
        public function notice( string $message, string $type = 'success' ): void {
                if ( '' === $message ) {
                        return;
                }

                $this->render(
                        'auth-notice.php',
                        array(
                                'message' => $message,
                                'type'    => 'error' === $type ? 'error' : 'success',
                        )
                );
        }
}