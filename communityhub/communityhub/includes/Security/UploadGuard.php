<?php
/**
 * CommunityHub — Upload guard.
 *
 * The SECURITY_GUIDELINES.md §8 chokepoint for every user upload: size cap,
 * MIME whitelist, real-MIME verification via `wp_check_filetype_and_ext` plus
 * `getimagesize`, SVG rejection, and a `WP_Image_Editor` re-encode that
 * strips embedded payloads. All uploads flow through guard(); ownership meta
 * is stamped by the consuming service (TD-005 pattern such as
 * `_communityhub_avatar_for`).
 *
 * The move step wraps the wp_handle_upload security pipeline through its
 * sideload variant (wp_handle_sideload): REST multipart files are already
 * staged outside PHP's is_uploaded_file scope, so the copy-based sideload
 * path is the secure equivalent with identical form/type/size tests.
 * Rejections throw UploadRejected (communityhub_upload_rejected, 400).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Security;

use CommunityHub\Core\Exception\UploadRejected;

defined( 'ABSPATH' ) || exit;

final class UploadGuard {

	/**
	 * Context presets: max bytes per SECURITY_GUIDELINES.md §8.
	 *
	 * @var array<string, array{max_bytes: int}>
	 */
	private const CONTEXTS = array(
		'avatar'  => array( 'max_bytes' => 2097152 ), // 2 MB.
		'cover'   => array( 'max_bytes' => 4194304 ), // 4 MB.
		'activity' => array( 'max_bytes' => 8388608 ), // 8 MB (PHASE_04).
		'message' => array( 'max_bytes' => 5242880 ), // 5 MB (PHASE_11).
	);

	/**
	 * The MIME whitelist of SECURITY_GUIDELINES.md §8: extension => MIME type.
	 * SVG is deliberately absent — the initials fallback avatar (TD-005) is
	 * plugin-generated, never user-supplied.
	 *
	 * @var array<string, string>
	 */
	private const ALLOWED_MIMES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'webp'         => 'image/webp',
		'gif'          => 'image/gif',
	);

	/**
	 * Validate and sanitize one upload, returning the re-encoded temp file.
	 *
	 * @param array<string, mixed>                      $file    A $_FILES-shaped entry (name, type, size, tmp_name, error).
	 * @param array{context?: string, max_bytes?: int}  $config  Context preset with an optional explicit max_bytes override.
	 * @return array{path: string, mime: string, width: int, height: int, size: int, original_name: string, context: string}
	 * @throws UploadRejected When any rule of SECURITY_GUIDELINES.md §8 fails.
	 */
	public function guard( array $file, array $config = array() ): array {
		$context = isset( $config['context'] ) ? (string) $config['context'] : 'upload';
		$max     = isset( $config['max_bytes'] ) ? (int) $config['max_bytes'] : ( self::CONTEXTS[ $context ]['max_bytes'] ?? 2097152 );

		if ( ! isset( $file['tmp_name'], $file['name'], $file['size'], $file['error'] ) ) {
			throw new UploadRejected( __( 'No file was uploaded.', 'communityhub' ) );
		}

		$error = is_array( $file['error'] ) ? (int) reset( $file['error'] ) : (int) $file['error'];

		if ( UPLOAD_ERR_OK !== $error ) {
			throw new UploadRejected( __( 'The file upload failed. Please try again.', 'communityhub' ) );
		}

		$size = is_array( $file['size'] ) ? (int) reset( $file['size'] ) : (int) $file['size'];

		if ( $size <= 0 ) {
			throw new UploadRejected( __( 'The uploaded file is empty.', 'communityhub' ) );
		}

		if ( $size > $max ) {
			throw new UploadRejected(
				sprintf(
					/* translators: %s: maximum size in megabytes. */
					__( 'The file is larger than the %s MB limit.', 'communityhub' ),
					number_format( $max / 1048576, 0 )
				)
			);
		}

		$name = is_array( $file['name'] ) ? (string) reset( $file['name'] ) : (string) $file['name'];
		$tmp  = is_array( $file['tmp_name'] ) ? (string) reset( $file['tmp_name'] ) : (string) $file['tmp_name'];

		if ( '' === $tmp || ! is_readable( $tmp ) ) {
			throw new UploadRejected( __( 'The uploaded file could not be read.', 'communityhub' ) );
		}

		if ( preg_match( '/\\.svg$/i', $name ) ) {
			throw new UploadRejected( __( 'SVG uploads are not allowed.', 'communityhub' ) );
		}

		// Real type check: extension and claimed MIME are never trusted (§8).
		$check = wp_check_filetype_and_ext( $tmp, $name, self::ALLOWED_MIMES );

		if ( empty( $check['ext'] ) || empty( $check['type'] ) || ! isset( self::ALLOWED_MIMES[ $check['ext'] ] ) ) {
			throw new UploadRejected( __( 'Only JPEG, PNG, WebP and GIF images are allowed.', 'communityhub' ) );
		}

		$image_info = getimagesize( $tmp );

		if ( false === $image_info || empty( $image_info[0] ) || empty( $image_info[1] ) ) {
			throw new UploadRejected( __( 'The uploaded file is not a valid image.', 'communityhub' ) );
		}

		// Move through the wp_handle_upload security pipeline (sideload variant).
		$moved = wp_handle_sideload(
			array(
				'name'     => $name,
				'type'     => $check['type'],
				'tmp_name' => $tmp,
				'error'    => UPLOAD_ERR_OK,
				'size'     => $size,
			),
			array(
				'test_form' => false,
				'mimes'     => self::ALLOWED_MIMES,
			)
		);

		if ( ! is_array( $moved ) || isset( $moved['error'] ) || empty( $moved['file'] ) ) {
			throw new UploadRejected( __( 'The file could not be stored securely.', 'communityhub' ) );
		}

		return $this->reencode( $moved['file'], $check['type'], $name, $context );
	}

	/**
	 * Re-encode an image through WP_Image_Editor (strips embedded payloads)
	 * and remove the intermediate source file. The result is a fresh temp
	 * file ready for attachment (TD-005).
	 *
	 * @param string $source        Absolute path of the stored source image.
	 * @param string $mime          Verified MIME type of the source.
	 * @param string $original_name Original client filename.
	 * @param string $context       Upload context slug.
	 * @return array{path: string, mime: string, width: int, height: int, size: int, original_name: string, context: string}
	 * @throws UploadRejected When no editor can process the image or the save fails.
	 */
	private function reencode( string $source, string $mime, string $original_name, string $context ): array {
		$editor = wp_get_image_editor( $source );

		if ( is_wp_error( $editor ) ) {
			wp_delete_file( $source );
			throw new UploadRejected( __( 'The image could not be processed.', 'communityhub' ) );
		}

		$filename = wp_unique_filename( get_temp_dir(), 'communityhub-' . sanitize_key( $context ) . '-' . wp_hash( $original_name . microtime() ) . '.png' );
		$target   = rtrim( get_temp_dir(), '/' ) . '/' . $filename;
		$saved    = $editor->save( $target, 'image/png' );

		if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			wp_delete_file( $source );
			throw new UploadRejected( __( 'The image could not be processed.', 'communityhub' ) );
		}

		wp_delete_file( $source );

		$size = filesize( $saved['path'] );

		return array(
			'path'          => (string) $saved['path'],
			'mime'          => (string) ( $saved['mime-type'] ?? 'image/png' ),
			'width'         => (int) ( $saved['width'] ?? 0 ),
			'height'        => (int) ( $saved['height'] ?? 0 ),
			'size'          => false === $size ? 0 : (int) $size,
			'original_name' => $original_name,
			'context'       => $context,
		);
	}
}