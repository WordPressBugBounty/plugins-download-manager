<?php

/**
 *
 */

namespace WPDM\MediaLibrary;


use WPDM\__\__;
use WPDM\__\Crypt;
use WPDM\__\Messages;
use WPDM\__\Template;
use WPDM\__\TempStorage;
use WPDM\__\FileSystem;
use WPDM\__\UI;
use WPDM\Package\PackageLocks;

class MediaAccessControl {
	function __construct() {
		add_action( 'init', array( $this, 'mediaDownload' ) );
		add_action( 'wp_ajax_wpdm_media_pass', array( $this, 'makeMediaPass' ) );
		add_action( 'wp_ajax_nopriv_wpdm_media_pass', array( $this, 'makeMediaPass' ) );

		if ( is_admin() ) {
			add_filter( 'attachment_fields_to_edit', array( $this, 'protectionSettings' ), null, 2 );
			add_action( 'wp_ajax_wpdm_media_access', array( $this, 'mediaAccessControl' ) );
			add_action( 'wp_ajax_make_media_public', array( $this, 'makeMediaPublic' ) );
			add_action( 'wp_ajax_make_media_private', array( $this, 'makeMediaPrivate' ) );
			add_action( 'admin_footer', array( $this, 'footerScripts' ) );
		} else {
			add_action( "init", array( $this, 'protectMediaLibrary' ), 8 );

		}

		add_shortcode( 'wpdm_media', array( $this, 'mediaShortcode' ) );


	}

	function mediaDownload() {
		if ( isset( $_REQUEST['__mediakey'] ) ) {
			$mediaid = TempStorage::get( '__wpdm_meida_key_' . wpdm_query_var( '__mediakey', 'txt' ) );
			if ( $mediaid > 0 ) {
				$file = get_attached_file( $mediaid );
				$file = apply_filters( "wpdm_media_download", $file, $mediaid );
				FileSystem::downloadFile( $file, basename( $file ), 10240, 0, array( 'play' => 1 ) );
				die();
			}
		}
	}


	function makeMediaPass() {
		if ( wpdm_query_var( '__xnonce' ) && wp_verify_nonce( wpdm_query_var( '__xnonce' ), NONCE_KEY ) ) {
			$mediaid  = Crypt::decrypt( wpdm_query_var( '__meida' ) );
			$password = get_post_meta( $mediaid, '__wpdm_media_pass', true );
			//wpdmdd([wpdm_query_var('__pswd'), $password]);
			$private = get_post_meta( $mediaid, '__wpdm_private', true );
			// Only a private item with a password has anything to guess. Unprotected or
			// missing items are never counted, so junk IDs can't leave counters behind.
			$protected = $private && (string) $password !== '';

			// Same lockout as package passwords: a few wrong guesses per IP and item, then a
			// wait. The nonce is public and reusable, so it doesn't slow guessing (CWE-307).
			if ( $protected ) {
				$wait = PackageLocks::passwordLockoutRemaining( 'media', $mediaid );
				if ( $wait > 0 ) {
					wp_send_json( array(
						'success' => false,
						'error'   => '<b>' . esc_html__( 'Error:', 'download-manager' ) . '</b> ' . esc_html( PackageLocks::passwordLockoutMessage( $wait ) )
					) );
				}
			}

			// Require the item to actually be private with a non-empty password, and
			// compare strictly (and in constant time) — '' == '' and numeric type-juggling
			// would otherwise hand out a download key for an unprotected/no-password item.
			if ( $protected && hash_equals( (string) $password, (string) wpdm_query_var( '__pswd' ) ) ) {
				PackageLocks::clearPasswordFailures( 'media', $mediaid );
				$mediakey  = uniqid();
				$xpire_sex = (int) get_option( '__wpdm_private_link_expiration_period' ) * (int) get_option( '__wpdm_private_link_expiration_period_unit' );
				$xpire_sex = $xpire_sex > 0 ? $xpire_sex : 30;
				TempStorage::set( '__wpdm_meida_key_' . $mediakey, $mediaid, $xpire_sex );
				wp_send_json( array( 'success' => true, '__mediakey' => $mediakey ) );
			}

			if ( $protected ) {
				PackageLocks::recordPasswordFailure( 'media', $mediaid );
			}
		}
		wp_send_json( array(
			'success' => false,
			'error'   => __( "<b>Error:</b> Wrong Password! Try Again.", "download-manager" )
		) );
	}

	function mediaShortcode( $params ) {
		if ( ! isset( $params['id'] ) || (int) $params['id'] < 1 ) {
			return __( "Missing ID!", "download-manager" );
		}
		$media = get_post( (int) $params['id'] );
		// Only attachments: any other ID would print the title of a draft or private post
		if ( ! $media || $media->post_type !== 'attachment' ) {
			return '';
		}

		$private = (bool) get_post_meta( $media->ID, '__wpdm_private', true );
		if ( $private && ! $this->userCanAccessMedia( $media->ID ) ) {
			// Don't reveal the title, size or URL of media the visitor may not open
			return apply_filters( 'wpdm_media_shortcode_denied', '', $media );
		}

		$media->path     = get_attached_file( $media->ID );
		$media->filesize = $media->path && file_exists( $media->path ) ? wpdm_file_size( $media->path ) : '';
		$picon           = ! substr_count( $media->post_mime_type, 'image' ) ? wp_get_attachment_image( $media->ID, 'thumbnail', true ) : UI::img( wpdm_dynamic_thumb( $media->path, [
			128,
			128
		], true ), 'Thumb', [ 'width' => 48 ] );
		$media->icon     = $picon;
		// Private media goes through the access handler (password and role checks) on every web server,
		// never the raw uploads URL, which only .htaccess rewrites protect
		$media->download_url = $private
			? add_query_arg( [ 'wpdmmediaid' => $media->ID, 'wpdmmedia' => get_post_meta( $media->ID, '_wp_attached_file', true ) ], home_url( '/index.php' ) )
			: wp_get_attachment_url( $media->ID );
		ob_start();
		include Template::locate( "media-shortcode.php", __DIR__ . '/views' );
		$content = ob_get_clean();

		return $content;
	}

	/**
	 * Whether the current visitor's role is allowed to open a private media file
	 * (same rule as protectMediaLibrary(); site admins always are)
	 */
	function userCanAccessMedia( $mediaId ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$access = get_post_meta( $mediaId, '__wpdm_media_access', true );
		if ( ! is_array( $access ) ) {
			$access = [ 'public' ];
		}
		$user_roles   = is_user_logged_in() ? (array) wp_get_current_user()->roles : [];
		$user_roles[] = 'public';

		return count( array_intersect( $user_roles, $access ) ) > 0;
	}

	/*
	function protectMediaLibrary(){
		if(isset($_REQUEST['wpdmmediaid'])){
			global $wpdb;
			$current_user = wp_get_current_user();
			$ID = wpdm_query_var('wpdmmediaid', 'int');
			$media = get_post($ID);
			if(!$media) Messages::fullPage('404', esc_attr__( 'Media not found!', "download-manager" ));
			$media_meta = wp_get_attachment_metadata($ID);
			//wpdmdd($media_meta);
			//wpdmdd($media);
			$media->path = str_replace(home_url('/'), ABSPATH.'/', $media->guid);
			$media->filesize = wpdm_file_size($media->path);

			$access = get_post_meta($media->ID, '__wpdm_media_access', true);
			if(!is_array($access)) $access = ['public'];
			$password = get_post_meta($media->ID, '__wpdm_media_pass', true);
			$private = get_post_meta($media->ID, '__wpdm_private', true);
			if(current_user_can('manage_options')) $private = false;
			$user_roles = is_user_logged_in() ? $current_user->roles + array('public') : array();
			$user_roles[] = 'public';
			$user_allowed = array_intersect($user_roles, $access);
			$user_allowed = count($user_allowed);
			if( $private && ( $password || !$user_allowed ) ) {

				if(!$user_allowed && substr_count($media->post_mime_type, 'image')) {
					$access_denied_placeholder = apply_filters("access_denied_placeholder", WPDM_BASE_DIR.'assets/images/denied.png', $media);
					FileSystem::downloadFile($access_denied_placeholder, basename($media->guid),  10240, 0, ['play' => 1]);
					die();
				}

				$picon = wp_get_attachment_image($media->ID, 'thumbnail', true);
				$keyvalid = true;
				$__hash = Crypt::encrypt($media->ID);
				$download_url = "";
				//wp_die('Direct access disabled!');
				Messages::fullPage("Error!", UI::div('Direct access disabled!', 'alert alert-danger', ['style' => 'display:table;margin: 0 auto']));

			}

			$upload_dir = wp_upload_dir();
			$file_path = wpdm_valueof($upload_dir, 'basedir').'/'.wpdm_query_var('wpdmmedia');
			// Containment: the resolved path must stay within the uploads dir so a
			// crafted wpdmmedia value cannot traverse out and read arbitrary files.
			$__base = realpath(wpdm_valueof($upload_dir, 'basedir'));
			$__real = realpath($file_path);
			if ($__real === false || $__base === false || strpos($__real, $__base . DIRECTORY_SEPARATOR) !== 0) {
				wp_die(__('Invalid file path!', 'download-manager'));
			}
			$file_path = $__real;
			$file_path = apply_filters("wpdm_media_download", $file_path, $media->ID);
			FileSystem::downloadFile($file_path, basename($file_path), 10240, 0, array('play' => 1));
			die();
		}
	}
	//*/

	function protectMediaLibrary() {
		if ( isset( $_REQUEST['wpdmmediaid'] ) ) {
			global $wpdb;
			$current_user = wp_get_current_user();
			$ID           = wpdm_query_var( 'wpdmmediaid', 'int' );
			$media        = get_post( $ID );
			if ( ! $media ) {
				Messages::fullPage( '404', esc_attr__( 'Media not found!', WPDM_TEXT_DOMAIN ) );
			}
			$media_meta = wp_get_attachment_metadata( $ID );
			//wpdmdd($media);
			$validFilenames = [ basename( wpdm_valueof( $media_meta, 'file' ) ), basename( $media->guid ) ];
			foreach ( $media_meta['sizes'] as $key => $item ) {
				$validFilenames[] = $item['file'];
			}
			$media_rel_path = get_post_meta( $media->ID, '_wp_attached_file', true );
			if ( ! $media_rel_path && isset( $media['file'] ) ) {
				$media_rel_path = $media['file'];
			}
			$validRelPath = str_replace( basename( $media_rel_path ), '', $media_rel_path );
			$reqFilename  = basename( $_REQUEST['wpdmmedia'] );
			//wpdmdd($reqFilename, $validFilenames, $_REQUEST['wpdmmedia'], $validRelPath);
			//wpdmdd(substr_count($media->guid, $_REQUEST['wpdmmedia']), $reqFilename, $validFilenames, in_array($reqFilename, $validFilenames));
			if ( ! in_array( $reqFilename, $validFilenames ) || substr_count( $media->guid, $_REQUEST['wpdmmedia'] ) === 0 ) {
				wp_die( __( 'Invalid file path!', 'download-manager' ) );
			}


			$upload_dir = wp_upload_dir();
			// wpdmdd($media);
			$media->path     = trailingslashit( $upload_dir['basedir'] ) . $media_rel_path;
			$media->filesize = wpdm_file_size( $media->path );

			$access = get_post_meta( $media->ID, '__wpdm_media_access', true );
			if ( ! is_array( $access ) ) {
				$access = [ 'public' ];
			}
			$password = get_post_meta( $media->ID, '__wpdm_media_pass', true );
			$private  = get_post_meta( $media->ID, '__wpdm_private', true );
			if ( current_user_can( 'manage_options' ) ) {
				$private = false;
			}
			$user_roles   = is_user_logged_in() ? $current_user->roles + array( 'public' ) : array();
			$user_roles[] = 'public';
			$user_allowed = array_intersect( $user_roles, $access );
			$user_allowed = count( $user_allowed );
			if ( $private && ( $password || ! $user_allowed ) ) {

				if ( ! $user_allowed && substr_count( $media->post_mime_type, 'image' ) ) {
					$access_denied_placeholder = apply_filters( "access_denied_placeholder", WPDM_BASE_DIR . 'assets/images/denied.png', $media );
					FileSystem::downloadFile( $access_denied_placeholder, basename( $media->guid ), 10240, 0, [ 'play' => 1 ] );
					die();
				}

				$picon        = ! substr_count( $media->post_mime_type, 'image' ) ? wp_get_attachment_image( $media->ID, 'thumbnail', true ) : UI::img( wpdm_dynamic_thumb( $media->path, [
					128,
					128
				], true ), 'Thumb', [ 'width' => 48 ] );
				$keyvalid     = true;
				$__hash       = Crypt::encrypt( $media->ID );
				$download_url = "";
				include Template::locate( "media-download.php", __DIR__ . '/views' );
				die();
			}

			//$upload_dir = wp_upload_dir();
			$file_path = $upload_dir['basedir'] . '/' . __::query_var( 'wpdmmedia' );
			// Containment: the resolved path must stay within the uploads dir so a
			// crafted wpdmmedia value cannot traverse out and read arbitrary files.
			$__base = realpath( $upload_dir['basedir'] );
			$__real = realpath( $file_path );
			if ( $__real === false || $__base === false || strpos( $__real, $__base . DIRECTORY_SEPARATOR ) !== 0 ) {
				wp_die( __( 'Invalid file path!', 'download-manager' ) );
			}
			$file_path = $__real;
			$file_path = apply_filters( "wpdm_media_download", $file_path, $media->ID );
			//wpdmdd($file_path);
			FileSystem::downloadFile( $file_path, basename( $file_path ), 10240, 0, array( 'play' => 1 ) );
			die();
		}
	}

	function updateMediaAccess() {
		$protected      = get_option( "__wpdm_media_private" );
		$protected      = $protected ? (array) json_decode( $protected ) : array();
		$upload_dir     = wp_upload_dir();
		$upload_dir     = $upload_dir['basedir'];
		$htaccess_rules = "<IfModule mod_rewrite.c>\nRewriteEngine On\n";
		foreach ( $protected as $id => $path ) {
			$path           = str_replace( $upload_dir . '/', "", $path );
			$file_dir       = preg_replace( "/\/([^\/]+)$/i", "/", $path );
			$htaccess_rules .= "RewriteRule ^({$path})$ ../../index.php?wpdmmediaid={$id}&wpdmmedia=$1\n";
			if ( wp_attachment_is_image( $id ) ) {
				$meta   = wp_get_attachment_metadata( $id );
				$thumbs = $meta['sizes'];
				foreach ( $thumbs as $size => $thumb ) {
					$_path          = $file_dir . $thumb['file'];
					$htaccess_rules .= "RewriteRule ^({$_path})$ ../../index.php?wpdmmediaid={$id}&wpdmmedia=$1&thumb={$size}\n";
				}
			}

		}
		$htaccess_rules .= "</IfModule>";
		file_put_contents( $upload_dir . '/.htaccess', $htaccess_rules );
	}

	function makeMediaPrivate() {

		__::isAuthentic( "mmpnonce", WPDM_PRI_NONCE, 'edit_posts' );
		$id = wpdm_query_var( 'mediaid' );
        // Verify user can edit this media
        if (!current_user_can('edit_post', $id)) {
            wp_send_json([
                    'success' => false,
                    'message' => __('You are not allowed to edit this media.', 'download-manager')
            ]);
        }
		//$meta = wp_get_attachment_metadata($id);
		//wpdmdd($meta);
		update_post_meta( $id, '__wpdm_media_access', wpdm_query_var( 'media_access' ) );
		update_post_meta( $id, '__wpdm_media_pass', wpdm_query_var( 'media_pass' ) );
		update_post_meta( $id, '__wpdm_private', 1 );
		$protected        = get_option( "__wpdm_media_private" );
		$protected        = $protected ? (array) json_decode( $protected ) : array();
		$protected[ $id ] = get_attached_file( $id );
		$protected        = json_encode( $protected );
		update_option( '__wpdm_media_private', $protected, 'no' );
		do_action( "wpdm_make_media_private" );
		$this->updateMediaAccess();

		$this->mediaAccessControl();
	}

	function makeMediaPublic() {

		__::isAuthentic( "mmpnonce", WPDM_PRI_NONCE, 'edit_posts' );

		$id = wpdm_query_var( 'mediaid' );

        // Verify user can edit this media
        if (!current_user_can('edit_post', $id)) {
            wp_send_json([
                    'success' => false,
                    'message' => __('You are not allowed to edit this media.', 'download-manager')
            ]);
        }

		delete_post_meta( $id, '__wpdm_media_access' );
		delete_post_meta( $id, '__wpdm_media_pass' );
		delete_post_meta( $id, '__wpdm_private' );
		$protected = get_option( "__wpdm_media_private" );
		$protected = $protected ? (array) json_decode( $protected ) : array();
		unset( $protected[ $id ] );
		$protected = json_encode( $protected );
		update_option( '__wpdm_media_private', $protected, 'no' );
		do_action( "wpdm_make_media_public" );
		$this->updateMediaAccess();
		$this->mediaAccessControl();
	}

	function mediaAccessControl() {

        __::isAuthentic('pmanonce', WPDM_PRI_NONCE, WPDM_ADMIN_CAP);

		$id                 = wpdm_query_var( 'mediaid' );
		$wpdm_media_access  = maybe_unserialize( get_post_meta( $id, '__wpdm_media_access', true ) );
		$wpdm_media_pass    = get_post_meta( $id, '__wpdm_media_pass', true );
		$wpdm_media_private = (int) get_post_meta( $id, '__wpdm_private', true );
		?>

        <div class="panel panel-default"
             id="__protm" <?php if ( $wpdm_media_private ) { ?> style="display: none" <?php } ?>>
            <div class="panel-body">
				<?php _e( 'This file is not protected.', 'download-manager' ) ?>
            </div>
            <div class="panel-footer">
                <button class="btn btn-success btn-block"
                        onclick="jQuery('#__protm').slideUp();jQuery('#__prots').slideDown();"><?php _e( 'Protect this file', 'download-manager' ); ?></button>
            </div>
        </div>

        <div id="__prots"
             class="panel panel-default" <?php if ( ! $wpdm_media_private ) { ?> style="display: none" <?php } ?>>
			<?php if ( $wpdm_media_private ) { ?>
                <div class="panel-body text-danger"><i class="fa fa-lock"></i>
                &mdash; <?php echo __( "This file is protected", "download-manager" ); ?></div><?php } ?>
            <div class="panel-heading"><?php _e( 'Password:', 'download-manager' ); ?></div>
            <div class="panel-body"><input type="text" value="<?php echo $wpdm_media_pass; ?>" id="media_pass"
                                           class="form-control"
                                           style="border-radius: 3px;border: 0;box-shadow: none !important;"
                                           name="media[password]"
                                           placeholder="<?php _e( 'Password', 'download-manager' ); ?>"/></div>
            <div class="panel-heading"
                 style="border-radius: 0;border-top: 1px solid #ddd"><?php _e( 'Allow Access:', 'download-manager' ); ?></div>
            <div class="panel-body" id="acx">

				<?php


				$selz = '';
				if ( is_array( $wpdm_media_access ) ) {
					$selz = ( in_array( 'public', $wpdm_media_access ) ) ? 'checked=checked' : '';
				}

				?>

                <label><input class="media_access" style="margin: 0" name="media[access][]" type="checkbox"
                              value="public" <?php echo $selz ?>> <?php echo __( "Public", "download-manager" ); ?>
                </label>
				<?php
				global $wp_roles;
				$roles = array_reverse( $wp_roles->role_names );
				unset( $roles['administrator'] );
				foreach ( $roles as $role => $name ) {


					if ( is_array( $wpdm_media_access ) ) {
						$sel = ( in_array( $role, $wpdm_media_access ) ) ? 'checked=checked' : '';
					} else {
						$sel = '';
					}


					?>
                    <label><input class="media_access" style="margin: 0" name="media[access][]" type="checkbox"
                                  value="<?php echo $role; ?>" <?php echo $sel ?>> <?php echo $name; ?></label>
				<?php } ?>

            </div>
			<?php do_action( "wpdm_meidia_access_settings" ); ?>
            <div class="panel-heading">
				<?php echo __( "Shortcode:", "download-manager" ) ?>
            </div>
            <div>
                <input onfocus="this.select()" type="text" readonly="readonly" class="form-control"
                       style="border: 0;box-shadow: none !important;text-align: center;background: #ffffff;font-family: monospace"
                       value="[wpdm_media id=<?php echo $id; ?>]"/>
            </div>
            <div class="panel-footer">
                <button class="btn btn-block btn-primary btn-sm" id="__makeprivate"
                        data-id="<?php echo $id; ?>"><?php _e( 'Apply restrictions', 'download-manager' ); ?></button>
            </div>
            <div class="panel-footer">
                <button class="btn btn-block btn-danger btn-sm" id="__makepublic"
                        data-id="<?php echo $id; ?>"><?php _e( 'Remove all restrictions', 'download-manager' ); ?></button>
            </div>
        </div>


        <style>
            #acx {
                height: 150px;
                overflow: auto;
            }

            #acx input[type=checkbox] {
                transform: scale(0.7);
                margin-top: -1px;
            }

            #acx label {
                font-weight: 400;
                padding: 0 15px;
                line-height: 18px;
                font-size: 10px;
                display: block;
                width: 100%;
            }
        </style>
		<?php
		die();
	}

	function footerScripts() {
		global $pagenow;
		?>
        <script>
            var xhr = null;
            jQuery(function ($) {

                $('body').on('click', '#__makepublic', function () {
                    $('#__prots').addClass('blockui');
                    $.post(ajaxurl, {
                        action: 'make_media_public',
                        mmpnonce: '<?php echo wp_create_nonce( WPDM_PRI_NONCE ); ?>',
                        mediaid: $(this).data('id')
                    }, function (res) {
                        $('#__prots').removeClass('blockui');
                        $('#__prots').slideUp();
                        $('#__protm').slideDown(function () {
                            $('#wpdm-media-access').html(res);
                        });
                    });
                });

                $('body').on('click', '#__makeprivate', function () {
                    $('#__prots').addClass('blockui');
                    var media_access = $("input.media_access:checkbox:checked").map(function () {
                        return $(this).val();
                    }).get();
                    $.post(ajaxurl, {
                        action: 'make_media_private',
                        mmpnonce: '<?php echo wp_create_nonce( WPDM_PRI_NONCE ); ?>',
                        mediaid: $(this).data('id'),
                        media_pass: $('#media_pass').val(),
                        media_access: media_access
                    }, function (res) {
                        $('#__prots').removeClass('blockui');
                        $('#wpdm-media-access').html(res);
                    });
                });
            });
        </script>
		<?php
	}

	function protectionSettings( $form_fields, $post ) {
		ob_start();
		//wpdmprecho($post);
		?>
        <script>
            jQuery(function ($) {
                $('.w3eden.media-access-control-container').remove();
                $('.attachment-info .details').after("<div class='w3eden media-access-control-container'><br style='clear:both;'/><hr style='clear:both;margin-bottom:10px'/><div  id='wpdm-media-access'><div class='panel panel-default'><div class='panel-body'><i class='fa fa-sun fa-spin'></i> <?php echo __( "Checking status...", "download-manager" ); ?></div></div></div></div>");
                xhr = $.ajax({
                    type: "GET",
                    url: ajaxurl,
                    data: "action=wpdm_media_access&mediaid=<?php echo $post->ID; ?>&pmanonce=<?php echo wp_create_nonce(WPDM_PRI_NONCE) ?>", //+$(this).data('id'),
                    success: function (res) {
                        $('#wpdm-media-access').html(res);
                    }
                });
            });
        </script><?php
		$html               = ob_get_clean();
		$form_fields["mac"] = array(
			"label" => '',
			"input" => "html", // this is default if "input" is omitted
			"html"  => $html
		);


		return $form_fields;
	}

}

