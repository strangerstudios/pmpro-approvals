<?php
/*
Plugin Name: Paid Memberships Pro - Approvals Add On
Plugin URI: https://www.paidmembershipspro.com/add-ons/approval-process-membership/
Description: Grants administrators the ability to approve/deny memberships after signup.
Version: 1.8.5
Author: Stranger Studios
Author URI: https://www.paidmembershipspro.com
Text Domain: pmpro-approvals
Domain Path: /languages
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PMPRO_APP_DIR', dirname( __FILE__ ) );

/**
 * Only load approvals after plugins have been loaded. Otherwise it may be loaded too early (e.g., before PMPro).
 */
function pmpro_approvals_plugins_loaded() {
	require PMPRO_APP_DIR . '/classes/class.approvalemails.php';
}
add_action( 'plugins_loaded', 'pmpro_approvals_plugins_loaded' );

function pmpro_approvals_load_email_templates() {
	if ( class_exists( 'PMPro_Email_Template' ) ) {
		require_once PMPRO_APP_DIR . '/classes/email-templates/class-pmpro-email-template-pmpro-approvals-admin-approved.php';
		require_once PMPRO_APP_DIR . '/classes/email-templates/class-pmpro-email-template-pmpro-approvals-admin-denied.php';
		require_once PMPRO_APP_DIR . '/classes/email-templates/class-pmpro-email-template-pmpro-approvals-admin-notification-approval.php';
		require_once PMPRO_APP_DIR . '/classes/email-templates/class-pmpro-email-template-pmpro-approvals-application-approved.php';
		require_once PMPRO_APP_DIR . '/classes/email-templates/class-pmpro-email-template-pmpro-approvals-application-denied.php';
	} else {
		// Legacy email templates.
		add_filter( 'pmproet_templates', array( 'PMPro_Approvals', 'pmproet_templates' ) );
	}
}
add_action( 'init', 'pmpro_approvals_load_email_templates', 8 );

class PMPro_Approvals {
	/*
		Attributes
	*/
	private static $instance = null;        // Refers to a single instance of this class.
	private static $pending_admin_emails = array(); // Admin pending emails waiting for checkout to finish.

	/**
	 * Constructor
	 * Initializes the plugin by setting localization, filters, and administration functions.
	 */
	private function __construct() {
		//activation/deactivation
		register_activation_hook( __FILE__, array( 'PMPro_Approvals', 'activation' ) );
		register_deactivation_hook( __FILE__, array( 'PMPro_Approvals', 'deactivation' ) );

		//initialize the plugin
		add_action( 'init', array( 'PMPro_Approvals', 'init' ) );
		add_action( 'plugins_loaded', array( 'PMPro_Approvals', 'text_domain' ) );

		// Filter the checkout email.
		add_filter( 'pmpro_email_filter', array( 'PMPro_Approvals', 'pmpro_email_filter' ) );
		add_filter( 'pmpro_email_filter', array( 'PMPro_Approvals', 'pmpro_include_user_fields_in_approvals_emails' ), 50 );

		//add support for PMPro BuddyPress Add On
		add_filter( 'pmpro_bp_directory_sql_parts', array( 'PMPro_Approvals', 'buddypress_sql' ), 10, 2 );

		// Mark the approval user meta as protected.
		add_filter( 'is_protected_meta', array( 'PMPro_Approvals', 'is_protected_meta' ), 10, 3 );
	}

	/**
	 * Creates or returns an instance of this class.
	 *
	 * @return  PMPro_Approvals A single instance of this class.
	 */
	public static function get_instance() {
		if ( null == self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Run code on init.
	 */
	public static function init() {
		//check that PMPro is active
		if ( ! defined( 'PMPRO_VERSION' ) ) {
			return;
		}

		//add admin menu items to 'Memberships' in WP dashboard and admin bar
		add_action( 'admin_menu', array( 'PMPro_Approvals', 'admin_menu' ) );
		add_action( 'admin_bar_menu', array( 'PMPro_Approvals', 'admin_bar_menu' ), 1000 );
		add_action( 'admin_init', array( 'PMPro_Approvals', 'admin_init' ) );

		//add approval section to edit user page
		$membership_level_capability = apply_filters( 'pmpro_edit_member_capability', 'manage_options' );
		if ( current_user_can( $membership_level_capability ) ) {
			//current user can change membership levels
			add_action( 'pmpro_after_membership_level_profile_fields', array( 'PMPro_Approvals', 'show_user_profile_status' ), 5 );
		} else {
			//current user can't change membership level; use different hooks
			add_action( 'edit_user_profile', array( 'PMPro_Approvals', 'show_user_profile_status' ) );
			add_action( 'show_user_profile', array( 'PMPro_Approvals', 'show_user_profile_status' ) );
		}

		//add the Approvals panel to the PMPro Member Edit screen (admin.php?page=pmpro-member)
		add_filter( 'pmpro_member_edit_panels', array( 'PMPro_Approvals', 'add_member_edit_panel' ) );

		//check approval status at checkout
		add_action( 'pmpro_checkout_preheader', array( 'PMPro_Approvals', 'pmpro_checkout_preheader' ) );

		//add an Email Confirmation column to the approvals list (only when the Email Confirmation Add On is active)
		add_action( 'pmpro_approvals_list_extra_cols_header', array( 'PMPro_Approvals', 'email_confirmation_column_header' ) );
		add_action( 'pmpro_approvals_list_extra_cols_body', array( 'PMPro_Approvals', 'email_confirmation_column_body' ) );

		//filter to add the approval membership level template
		add_filter( 'pmpro_membershiplevels_template_level', array( 'PMPro_Approvals', 'pmpro_membershiplevels_template_level' ), 10, 2 );

		//filter membership and content access
		add_filter( 'pmpro_has_membership_level', array( 'PMPro_Approvals', 'pmpro_has_membership_level' ), 10, 3 );
		add_filter( 'pmpro_has_membership_access_filter', array( 'PMPro_Approvals', 'pmpro_has_membership_access_filter' ), 10, 4 );

		//load checkbox in membership level edit page for users to select.
		if ( defined( 'PMPRO_VERSION' ) && PMPRO_VERSION >= '2.9' ) {
			add_action( 'pmpro_membership_level_before_billing_information', array( 'PMPro_Approvals', 'pmpro_membership_level_settings' ) );
		} else {
			add_action( 'pmpro_membership_level_after_other_settings', array( 'PMPro_Approvals', 'pmpro_membership_level_settings' ) );
		}
		add_action( 'pmpro_save_membership_level', array( 'PMPro_Approvals', 'pmpro_save_membership_level' ) );

		//Add code for filtering checkouts, confirmation, and content filters
		add_filter( 'pmpro_no_access_message_header', array( 'PMPro_Approvals', 'pmpro_no_access_message_header' ) ); // PMPro v3.1+.
		add_filter( 'pmpro_no_access_message_body', array( 'PMPro_Approvals', 'pmpro_non_member_text_filter' ) ); // PMPro v3.1+.
		add_filter( 'pmpro_non_member_text_filter', array( 'PMPro_Approvals', 'pmpro_non_member_text_filter' ) ); // Pre-PMPro 3.1
		// Show approval status on the account page per-level-card.
		add_action( 'pmpro_membership_account_after_level_card_content', array( 'PMPro_Approvals', 'pmpro_account_membership_level_status' ), 10, 1 );
		add_filter( 'pmpro_confirmation_message', array( 'PMPro_Approvals', 'pmpro_confirmation_message' ), 10, 2 );
		add_action( 'pmpro_before_change_membership_level', array( 'PMPro_Approvals', 'pmpro_before_change_membership_level' ), 10, 4 );
		add_action( 'pmpro_after_change_membership_level', array( 'PMPro_Approvals', 'pmpro_after_change_membership_level' ), 10, 2 );
		add_action( 'pmpro_after_all_membership_level_changes', array( 'PMPro_Approvals', 'pmpro_after_all_membership_level_changes' ) );

		//Integrate with Member Directory.
		add_filter( 'pmpro_member_directory_sql_parts', array( 'PMPro_Approvals', 'pmpro_member_directory_sql_parts'), 10, 9 );

		//Integrate with Pay By Check Add On
		add_action( 'pmpro_approvals_after_approve_member', array( 'PMPro_Approvals', 'pmpro_pay_by_check_approve' ), 10, 2 );

		//plugin row meta
		add_filter( 'plugin_row_meta', array( 'PMPro_Approvals', 'plugin_row_meta' ), 10, 2 );

		//plugin action links
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( 'PMPro_Approvals', 'plugin_action_links' ) );
	}

	/**
	* Run code on admin init
	*/
	public static function admin_init() {
		// Deprecated: core has not displayed the Members List Pending link since PMPro 2.4.5, so it was removed.
		if ( has_filter( 'pmpro_approvals_members_list_status' ) ) {
			apply_filters_deprecated( 'pmpro_approvals_members_list_status', array( array( 'oldmembers', 'cancelled', 'expired' ) ), '1.8.3', '', __( 'The Members List Pending link has been removed; this filter has no effect.', 'pmpro-approvals' ) );
		}

		// Get role of administrator
		$role = get_role( 'administrator' );
		
		// Check if role exists
		if ( ! $role ) {
			// Role not available yet, try again on next init
			return;
		}
		
		// Add custom capability to administrator (add_cap is idempotent)
		$role->add_cap( 'pmpro_approvals' );
		
		// Make sure the current user has the updated cap
		global $current_user;
		if ( isset( $current_user->ID ) && $current_user->ID > 0 ) {
			setup_userdata( $current_user->ID );
		}
	}

	/**
	* Run code on activation
	*/
	public static function activation() {
		//add Membership Approver role
		remove_role( 'pmpro_approver' );  //in case we updated the caps below
		add_role(
			'pmpro_approver', 'Membership Approver', array(
				'read'                   => true,
				'pmpro_memberships_menu' => true,
				'pmpro_memberslist'      => true,
				'pmpro_approvals'        => true,
			)
		);
	}

	/**
	* Run code on deactivation
	*/
	public static function deactivation() {
		//remove Membership Approver role
		remove_role( 'pmpro_approver' );
	}

	/**
	 * Create the submenu item 'Approvals' under the 'Memberships' link in WP dashboard.
	 * Fires during the "admin_menu" action.
	 */
	public static function admin_menu() {
		global $menu, $submenu;
		
		if ( ! defined( 'PMPRO_VERSION' ) ) {
			return;
		}

		$approval_menu_text = __( 'Approvals', 'pmpro-approvals' );
		
		$user_count = self::getApprovalCount();

		if ( $user_count > 0 ) {
			$approval_menu_text .= ' <span class="wp-core-ui wp-ui-notification pmpro-issue-counter" style="display: inline; padding: 1px 7px 1px 6px!important; border-radius: 50%; color: #fff; ">' . $user_count . '</span>';

			foreach ( $menu as $key => $value ) {
				if ( $menu[ $key ][1] === 'pmpro_memberships_menu' ) {
					$menu[ $key ][0] .= ' <span class="update-plugins"><span class="update-count"> ' . $user_count . '</span></span>';
				}
			}
		}

		if ( ! defined( 'PMPRO_VERSION' ) ) {
			return;
		}

		if ( version_compare( PMPRO_VERSION, '2.0' ) >= 0 ) {
			add_submenu_page( 'pmpro-dashboard', __( 'Approvals', 'pmpro-approvals' ), $approval_menu_text, 'pmpro_approvals', 'pmpro-approvals', array( 'PMPro_Approvals', 'admin_page_approvals' ) );
		} else {
			add_submenu_page( 'pmpro-membershiplevels', __( 'Approvals', 'pmpro-approvals' ), $approval_menu_text, 'pmpro_approvals', 'pmpro-approvals', array( 'PMPro_Approvals', 'admin_page_approvals' ) );
		}
	}

	/**
	 * Create 'Approvals' link under the admin bar link 'Memberships'.
	 * Fires during the "admin_bar_menu" action.
	 */
	public static function admin_bar_menu() {
		global $wp_admin_bar;

		//check capabilities (TODO: Define a new capability (pmpro_approvals) for managing approvals.)
		if ( ! is_super_admin() && ! current_user_can( 'pmpro_approvals' ) || ! is_admin_bar_showing() ) {
			return;
		}
		//default title for admin bar menu
		$title = __( 'Approvals', 'pmpro-approvals' );

		$user_count = self::getApprovalCount();

		//if returned data contains pending users, adjust the title of the admin bar menu.
		if ( $user_count > 0 ) {
			$title .= ' <span class="wp-core-ui wp-ui-notification pmpro-issue-counter" style="display: inline; padding: 1px 7px 1px 6px!important; border-radius: 50%; color: #fff; background:red; background:#CA4A1E;">' . $user_count . '</span>';
		}

		//add the admin link
		$wp_admin_bar->add_menu(
			array(
				'id'     => 'pmpro-approvals',
				'title'  => $title,
				'href'   => get_admin_url( null, '/admin.php?page=pmpro-approvals' ),
				'parent' => 'paid-memberships-pro',
			)
		);
	}

	/**
	 * Load the Approvals admin page.
	 */
	public static function admin_page_approvals() {
		if ( ! empty( $_REQUEST['user_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing between admin views; actions verify their own nonce.
			require_once dirname( __FILE__ ) . '/adminpages/userinfo.php';
		} else {
			require_once dirname( __FILE__ ) . '/adminpages/approvals.php';
		}
	}

	/**
	 * Get options for level.
	 */
	public static function getOptions( $level_id = null ) {
		$options = get_option( 'pmproapp_options', array() );

		if ( ! empty( $level_id ) ) {
			if ( ! empty( $options[ $level_id ] ) ) {
				$r = $options[ $level_id ];
			} else {
				$r = array(
					'requires_approval' => 0,
					'restrict_checkout' => 0,
				);
			}
		} else {
			$r = $options;

			//clean up extra values that were accidentally stored in here in old versions
			if ( isset( $r['requires_approval'] ) ) {
				unset( $r['requires_approval'] );
			}
			if ( isset( $r['restrict_checkout'] ) ) {
				unset( $r['restrict_checkout'] );
			}
		}

		return $r;
	}

	/**
	 * Save options for level.
	 */
	public static function saveOptions( $options ) {
		update_option( 'pmproapp_options', $options, 'no' );
	}

	/**
	 * Check if a level requires approval
	 */
	public static function requiresApproval( $level_id = null ) {
		//no level?
		if ( empty( $level_id ) ) {
			return false;
		}

		$options = self::getOptions( $level_id );
		
		$requires_approval = apply_filters( 'pmpro_approvals_level_requires_approval', $options['requires_approval'], $level_id);
		
		return $requires_approval;
	}

    /**
     * Check if level has a restriction level at checkout
     */
    public static function restrictCheckout( $level_id = null ) {
        //no level?
        if ( empty( $level_id ) ) {
            return false;
        }
        
        $options = self::getOptions( $level_id );

        $restrict_checkout = apply_filters( 'pmpro_approvals_level_restrict_checkout', $options['restrict_checkout'], $level_id);

        return $restrict_checkout;
    }

	/**
	* Load check box to make level require membership.
	*/
	public static function pmpro_membership_level_settings() {
		$level_id = isset( $_REQUEST['edit'] ) ? intval( $_REQUEST['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; displays settings on the level edit screen.

		// Get the template if passed in the URL.
		if ( isset( $_REQUEST['template'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; selects default settings for display.
			$template = sanitize_text_field( wp_unslash( $_REQUEST['template'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; selects default settings for display.
		} else {
			$template = false;
		}

		// Get approval settings or set defaults if this is a new approvals level.
		if ( $level_id > 0 ) {
			$options = self::getOptions( $level_id );
		} elseif ( $template === 'approvals' ) {
			$options = array(
				'requires_approval' => true,
				'restrict_checkout' => true,
			);
		} else {
			$options = array(
				'requires_approval' => false,
				'restrict_checkout' => false,
			);
		}

		//figure out approval_setting from the actual options
		if ( ! $options['requires_approval'] && ! $options['restrict_checkout'] ) {
			$approval_setting = 0;
		} elseif ( $options['requires_approval'] && ! $options['restrict_checkout'] ) {
			$approval_setting = 1;
		} elseif ( ! $options['requires_approval'] && $options['restrict_checkout'] ) {
			$approval_setting = 2;
		} else {
			$approval_setting = 3;
		}

		//get all levels for which level option
		$levels = pmpro_getAllLevels( true, true );
		if ( isset( $levels[ $level_id ] ) ) {
			unset( $levels[ $level_id ] );   //remove this level

		}

		// Hide or show this section based on settings
		if ( $template === 'approvals' || $approval_setting > 0 ) {
			$section_visibility = 'shown';
			$section_activated = 'true';
		} else {
			$section_visibility = 'hidden';
			$section_activated = 'false';
		}
		?>
		<div id="approval-settings" class="pmpro_section" data-visibility="<?php echo esc_attr( $section_visibility ); ?>" data-activated="<?php echo esc_attr( $section_activated ); ?>">
			<div class="pmpro_section_toggle">
				<button class="pmpro_section-toggle-button" type="button" aria-expanded="<?php echo $section_visibility === 'hidden' ? 'false' : 'true'; ?>">
					<span class="dashicons dashicons-arrow-<?php echo $section_visibility === 'hidden' ? 'down' : 'up'; ?>-alt2"></span>
					<?php esc_html_e( 'Approval Settings', 'pmpro-approvals' ); ?>
				</button>
			</div>
			<div class="pmpro_section_inside" <?php echo $section_visibility === 'hidden' ? 'style="display: none"' : ''; ?>>
				<p>
					<?php
						$approval_settings_link = '<a title="' . esc_attr__( 'Paid Memberships Pro - Approvals Add On Documentation', 'pmpro-approvals' ) . '" target="_blank" rel="nofollow noopener" href="https://www.paidmembershipspro.com/add-ons/approval-process-membership/?utm_source=plugin&utm_medium=pmpro-approvals&utm_campaign=add-ons">' . esc_html__( 'Approvals Add On', 'pmpro-approvals' ) . '</a>';

						// translators: %s: Link to Approvals Add On documentation.
						$approval_settings_text = sprintf(  
                            __( 'Learn more about using the %s.', 'pmpro-approvals' ),  
                            $approval_settings_link  
                        );  

						echo wp_kses_post( $approval_settings_text );
					?>
				</p>
				<table class="form-table">
					<tbody>
						<tr>
							<th scope="row" valign="top"><label for="approval_setting"><?php esc_html_e( 'Requires Approval?', 'pmpro-approvals' ); ?></label></th>
							<td>
								<select id="approval_setting" name="approval_setting">
									<option value="0" <?php selected( $approval_setting, 0 ); ?>><?php esc_html_e( 'No.', 'pmpro-approvals' ); ?></option>
									<option value="1" <?php selected( $approval_setting, 1 ); ?>><?php esc_html_e( 'Yes. Admin must approve new members for this level.', 'pmpro-approvals' ); ?></option>
									<?php if ( ! empty( $levels ) ) { ?>
										<option value="2" <?php selected( $approval_setting, 2 ); ?>><?php esc_html_e( 'Yes. User must have an approved membership for a different level.', 'pmpro-approvals' ); ?></option>
										<option value="3" <?php selected( $approval_setting, 3 ); ?>><?php esc_html_e( 'Yes. User must have an approved membership for a different level AND admin must approve new members for this level.', 'pmpro-approvals' ); ?></option>
									<?php } ?>
								</select>
							</td>
						</tr>
						<?php if ( ! empty( $levels ) ) { ?>
						<tr 
						<?php
						if ( $approval_setting < 2 ) {
				?>
			 style="display: none;"<?php } ?>>
							<th scope="row" valign="top"><label for="approval_restrict_level"><?php esc_html_e( 'Which Level?', 'pmpro-approvals' ); ?></label></th>
							<td>
								<select id="approval_restrict_level" name="approval_restrict_level">					
								<?php
								foreach ( $levels as $level ) {
									?>
									<option value="<?php echo esc_attr( $level->id ); ?>" <?php selected( $options['restrict_checkout'], $level->id ); ?>><?php echo esc_html( $level->name ); ?></option>
										<?php
								}
								?>
								</select>
								<?php
								foreach ( $levels as $level ) {
									if ( self::requiresApproval( $level->id ) ) {
										continue;
									}
									?>
									<p class="description pmproap-restrict-level-notice" data-level="<?php echo esc_attr( $level->id ); ?>" style="display: none;">
										<?php
										/* translators: %1$s: membership level name */
										echo esc_html( sprintf( __( '%1$s does not require approval, so any member of %1$s can check out for this level. To require an admin-approved membership, set %1$s to "Yes. Admin must approve new members for this level."', 'pmpro-approvals' ), $level->name ) );
										?>
									</p>
									<?php
								}
								?>
							</td>
						</tr>
						<?php } ?>
					</tbody>
				</table>
				<?php if ( ! empty( $levels ) ) { ?>
					<script>
						jQuery(document).ready(function() {
							function pmproap_toggleWhichLevel() {
								if(jQuery('#approval_setting').val() > 1)
									jQuery('#approval_restrict_level').closest('tr').show();
								else
									jQuery('#approval_restrict_level').closest('tr').hide();

								//warn if the chosen level does not require approval
								jQuery('.pmproap-restrict-level-notice').hide();
								jQuery('.pmproap-restrict-level-notice[data-level="' + jQuery('#approval_restrict_level').val() + '"]').show();
							}
							
							//bind to approval setting and level changes
							jQuery('#approval_setting, #approval_restrict_level').change(function() { pmproap_toggleWhichLevel(); });
							
							//run on load
							pmproap_toggleWhichLevel();
						});
					</script>
				<?php } ?>
			</div> <!-- end pmpro_section_inside -->
		</div> <!-- end pmpro_section -->
		<?php
	}

	/**
	 * Save settings when editing the membership level
	 * Fires on pmpro_save_membership_level
	 */
	public static function pmpro_save_membership_level( $level_id ) {
		global $msg, $msgt, $saveid, $edit;

		// Nonce and capability are verified by PMPro core before pmpro_save_membership_level fires (adminpages/membershiplevels.php).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		//get value
		if ( ! empty( $_REQUEST['approval_setting'] ) ) {
			$approval_setting = intval( $_REQUEST['approval_setting'] );
		} else {
			$approval_setting = 0;
		}

		if ( ! empty( $_REQUEST['approval_restrict_level'] ) ) {
			$restrict_checkout = intval( $_REQUEST['approval_restrict_level'] );
		} else {
			$restrict_checkout = 0;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		//figure out requires_approval and restrict_checkout value from setting
		if ( $approval_setting == 1 ) {
			$requires_approval = 1;
			$restrict_checkout = 0;
		} elseif ( $approval_setting == 2 ) {
			$requires_approval = 0;
			//restrict_checkout set correctly above from input, but check that a level was chosen
		} elseif ( $approval_setting == 3 ) {
			$requires_approval = 1;
			//restrict_checkout set correctly above from input, but check that a level was chosen
		} else {
			//assume 0, all off
			$requires_approval = 0;
			$restrict_checkout = 0;
		}

		//get options
		$options = self::getOptions();

		//create array if we don't have options for this level already
		if ( empty( $options[ $level_id ] ) ) {
			$options[ $level_id ] = array();
		}

		//update options
		$options[ $level_id ]['requires_approval'] = $requires_approval;
		$options[ $level_id ]['restrict_checkout'] = $restrict_checkout;

		//save it
		self::saveOptions( $options );
	}

	/**
	 * Deny access to member content if user is not approved
	 * Fires on pmpro_has_membership_access_filter
	 */
	public static function pmpro_has_membership_access_filter( $access, $post, $user, $levels ) {

		// If we don't have access now, we still won't
		if ( ! $access ) {
			return $access;
		}

		// No user, this must be open to everyone.
		if ( empty( $user ) || empty( $user->ID ) ) {
			return $access;
		}

		// No levels, must be open
		if ( empty( $levels ) ) {
			return $access;
		}

		// Return whether the user has this level.
		return self::pmpro_has_membership_level( $access, $user->ID, wp_list_pluck( $levels, 'id' ) );
	}

	/**
	 * Deny access for shortcode specific content to pending members.
	 * @since 1.4
	 * @deprecated 1.6.2
	 */
	public static function pmpro_member_shortcode_access( $access, $content, $levels, $delay ) {
		_deprecated_function( __FUNCTION__, '1.6.2', 'pmpro_has_membership_level' );

		global $current_user;
		
		// Bail if they are not logged-in, default behavior.
		if ( ! is_user_logged_in()  ) {
			return $access;
		}

		// Bail if the user is logged in but doesn't have a membership level.
		if ( ! pmpro_hasMembershipLevel() ) {
			return $access;
		}

		// If no levels are defined but they aren't approved. Let's set this to false.
		if ( empty( $levels ) && ! self::isApproved( $current_user->ID ) ) {
			return false;
		}

		if ( self::isApproved( $current_user->ID ) ) {
			return $access;
		}

		return $access;
	}

	/**
	 * Filter hasMembershipLevel to return false
	 * if a user is not approved.
	 * Fires on pmpro_has_membership_level filter
	 */
	public static function pmpro_has_membership_level( $haslevel, $user_id, $levels ) {
		global $pmpro_pages;

		// Create a local copy of the global $pmpro_pages array.
		$allowed_pages = $pmpro_pages;

		// Remove these pages from the local copy, because we may want to restrict the directory and profile pages.
		unset( $allowed_pages['directory'] );
		unset( $allowed_pages['profile'] );
		
		// Let members access PMPro pages, PMPro can handle the cases here.
		if ( is_page( $allowed_pages ) ) {
			return $haslevel;
		}

		//if already false, skip
		if ( ! $haslevel ) {
			return $haslevel;
		}

		// Show the real levels on admin page loads only. admin-ajax.php also serves frontend and webhook requests, so approval checks still apply there.
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $haslevel;
		}

		//no user, skip
		if ( empty( $user_id ) ) {
			return $haslevel;
		}

		// Ensure that $levels is an array and process special cases.
		if ( $levels !== '0' && $levels !== 0 && empty( $levels ) ) {
			// This is a special case that checks if the user has access to any level.
			$user_levels = pmpro_getMembershipLevelsForUser( $user_id );
			$levels = wp_list_pluck( $user_levels, 'id' );
		} else {
			// Make sure that $levels is an array.
			$levels = is_array( $levels ) ? $levels : array( $levels );

			// These are cases that we specifically don't handle.
			// Also don't handle negative cases.
			$unhandled_cases = array(
				0, // No level.
				'0', // No level.
				'L', // Logged in.
				'l', // Logged in.
				'E', // Expired
				'e', // Expired.
			);
			foreach( $levels as $level ) {
				if ( in_array( $level, $unhandled_cases, true ) ) { // Strict comparison to ensure type safety.
					return $haslevel;
				}

				if ( '-' === substr( (string) $level, 0, 1 ) ) {
					return $haslevel;
				}
			}
		}

		//now we need to check if the user is approved for ANY of the $levels
		$haslevel = false;
		foreach ( $levels as $level ) {
			if ( self::isApproved( $user_id, $level ) ) {
				$haslevel = true;
				break;
			}
		}

		return $haslevel;
	}

	/**
	 * Show potential errors on the checkout page.
	 * Note that the precense of these errors will halt checkout as well.
	 */
	public static function pmpro_checkout_preheader() {
		global $pmpro_level, $current_user;

		//are they denied for this level?
		if ( self::isDenied( null, $pmpro_level->id ) ) {
			pmpro_setMessage( __( 'Your previous application for this level has been denied. You will not be allowed to check out.', 'pmpro-approvals' ), 'pmpro_error' );
		}

		//does this level require approval of another level?
		$restrict_checkout = self::restrictCheckout( $pmpro_level->id );
		if ( $restrict_checkout ) {
			$other_level = pmpro_getLevel( $restrict_checkout );

			//check that they are approved and not denied for that other level
			if ( self::isDenied( null, $restrict_checkout ) ) {
				pmpro_setMessage( sprintf( __( 'Since your application to the %s level has been denied, you may not check out for this level.', 'pmpro-approvals' ), $other_level->name ), 'pmpro_error' );
			} elseif ( self::isPending( null, $restrict_checkout ) ) {
				//note we use pmpro_getMembershipLevelForUser instead of pmpro_hasMembershipLevel because the latter is filtered
				$user_level = pmpro_getMembershipLevelForUser( $current_user->ID );
				if ( ! empty( $user_level ) && $user_level->id == $other_level->id ) {
					//already applied but still pending
					pmpro_setMessage( sprintf( __( 'Your application to %s is still pending.', 'pmpro-approvals' ), $other_level->name ), 'pmpro_error' );
				} else {
					//haven't applied yet, check if the level is hidden
					if ( isset( $other_level->hidden ) && true == $other_level->hidden ) {
						pmpro_setMessage( sprintf( __( 'You must be approved for %s before checking out here.', 'pmpro-approvals' ), $other_level->name ), 'pmpro_error' );
					} else {
						pmpro_setMessage( sprintf( __( 'You must register and be approved for <a href="%1$s">%2$s</a> before checking out here.', 'pmpro-approvals' ), pmpro_url( 'checkout', '?level=' . $other_level->id ), $other_level->name ), 'pmpro_error' );
					}
				}
			}
		}
	}

	/**
	 * Get User Approval Meta
	 */
	public static function getUserApproval( $user_id = null, $level_id = null ) {
		//default to false
		$user_approval = false;     //false will function as a kind of N/A at times

		//default to the current user
		if ( empty( $user_id ) ) {
			global $current_user;
			$user_id = $current_user->ID;
		}

		//get approval status for this level from user meta
		if ( ! empty( $user_id ) ) {
			//default to the user's current level
			if ( empty( $level_id ) ) {
				_doing_it_wrong( __FUNCTION__, esc_html__( 'You should pass a level ID to getUserApproval.', 'pmpro-approvals' ), '1.5' );
				$level = pmpro_getMembershipLevelForUser( $user_id );
				if ( ! empty( $level ) ) {
					$level_id = $level->id;
				}
			}

			//if we have a level, surface the recorded approval decision
			if ( ! empty( $level_id ) ) {
				if ( ! self::requiresApproval( $level_id ) ) {
					//approval not required; treat as approved if they actually hold the level
					if ( self::hasMembershipLevelSansApproval( $level_id, $user_id ) ) {
						$user_approval = array( 'status' => 'approved' );
					}
				} else {
					//approval required. Surface the admin's recorded decision regardless of whether
					//the member currently has access to the level (e.g. while email confirmation is
					//still pending). Access to the level is enforced separately by the membership filters.
					$user_approval = get_user_meta( $user_id, 'pmpro_approval_' . $level_id, true );

					//no decision recorded yet, but they already hold the level (e.g. were granted it
					//before approval was required), so treat them as approved
					if ( ( empty( $user_approval ) || ! is_array( $user_approval ) ) && self::hasMembershipLevelSansApproval( $level_id, $user_id ) ) {
						$user_approval = array( 'status' => 'approved' );
					}
				}
			}
		}

		return $user_approval;
	}

	/**
	 * Returns status of a given or current user. Returns 'approved', 'denied' or 'pending'.
	 * If the users level does not require approval it will not return anything.
	 */
	public static function getUserApprovalStatus( $user_id = null, $level_id = null, $short = true ) {

		global $current_user;

		//check if user ID is blank, set to current user ID.
		if ( empty( $user_id ) ) {
			$user_id = $current_user->ID;
		}

		//get the PMPro level for the user
		if ( empty( $level_id ) ) {
			_doing_it_wrong( __FUNCTION__, esc_html__( 'You should pass a level ID to getUserApprovalStatus.', 'pmpro-approvals' ), '1.5' );
			$level    = pmpro_getMembershipLevelForUser( $user_id );
			
			if ( ! empty( $level ) ) {
				$level_id = $level->ID;
			}
			
		} else {
			$level = pmpro_getLevel( $level_id );
		}

		//make sure we have a user and level by this point
		if ( empty( $level ) || empty( $user_id ) || empty( $level_id ) ) {
			return false;
		}

		//check if level requires approval.
		if ( ! self::requiresApproval( $level_id ) ) {
			return;
		}

		//Get the user approval status. If it's not Approved/Denied it's set to Pending.
		if ( ! self::isPending( $user_id, $level_id ) ) {

			$approval_data = self::getUserApproval( $user_id, $level_id );

			if ( $short ) {
				if ( ! empty( $approval_data ) ) {
					$status = $approval_data['status'];
				} else {
					$status = __( 'approved', 'pmpro-approvals' );
				}
			} else {
				if ( ! empty( $approval_data ) ) {
					$approver = get_userdata( $approval_data['who'] );
					if ( current_user_can( 'edit_users' ) ) {
						$approver_text = '<a href="' . get_edit_user_link( $approver->ID ) . '">' . esc_attr( $approver->display_name ) . '</a>';
					} elseif ( current_user_can( 'pmpro_approvals' ) ) {
						$approver_text = $approver->display_name;
					} else {
						$approver_text = '';
					}

					if ( $approver_text ) {
						$status = sprintf( __( '%1$s on %2$s by %3$s', 'pmpro-approvals' ), ucwords( $approval_data['status'] ), date_i18n( get_option( 'date_format' ), $approval_data['timestamp'] ), $approver_text );
					} else {
						$status = sprintf( __( '%1$s on %2$s', 'pmpro-approvals' ), ucwords( $approval_data['status'] ), date_i18n( get_option( 'date_format' ), $approval_data['timestamp'] ) );
					}
				} else {
					$status = __( 'Approved', 'pmpro-approvals' );
				}
			}
		} else {

			if ( $short ) {
				$status = __( 'pending', 'pmpro-approvals' );
			} else {
				$status = sprintf( __( 'Pending Approval for %s', 'pmpro-approvals' ), $level->name );
			}
		}

		$status = apply_filters( 'pmpro_approvals_status_filter', $status, $user_id, $level_id );

		return $status;
	}

	/**
	 * Get user approval statuses for all levels that require approval
	 * Level IDs are used for the index the array
	 */
	public static function getUserApprovalStatuses( $user_id = null, $short = false ) {
		//default to current user
		if ( empty( $user_id ) ) {
			global $current_user;
			$user_id = $current_user->ID;
		}

		$approval_levels = self::getApprovalLevels();
		$r               = array();
		foreach ( $approval_levels as $level_id ) {
			$r[ $level_id ] = self::getUserApprovalStatus( $user_id, $level_id, $short );
		}

		return $r;
	}

	/**
	 * Check if a user is approved.
	 */
	public static function isApproved( $user_id = null, $level_id = null ) {
		//default to the current user
		if ( empty( $user_id ) ) {
			global $current_user;
			$user_id = $current_user->ID;
		}

		//get approval for this user/level
		$user_approval = self::getUserApproval( $user_id, $level_id );

		if ( empty( $user_approval ) || ! is_array( $user_approval ) ) {
			// Check if the user had this level before it was set to require approval.
			if ( ! empty( $level_id ) && self::hasMembershipLevelSansApproval( $level_id, $user_id ) ) {
				$user_approval = array( 'status' => 'approved' );
			} else {
				$user_approval = array( 'status' => 'pending' );
			}
		}

		/**
		 * @filter pmproap_user_is_approved - Filter to override whether the user ID is approved for access to for the level ID
		 *
		 * @param bool      $is_approved - Whether the $user_id is approved for the specified $level_id
		 * @param int       $user_id - The ID of the User being tested for approval
		 * @param int       $level_id - The ID of the Membership Level the $user_id is being thested for approval
		 * @param array     $user_approval - The approval status information for the user_id/level_id
		 *
		 * @return bool
		 */
		return apply_filters( 'pmproap_user_is_approved', ( 'approved' == $user_approval['status'] ? true : false ), $user_id, $level_id, $user_approval );
	}

	/**
	 * Check if a user is approved.
	 */
	public static function isDenied( $user_id = null, $level_id = null ) {
		//get approval for this user/level
		$user_approval = self::getUserApproval( $user_id, $level_id );

		//if no array, return false
		if ( empty( $user_approval ) || ! is_array( $user_approval ) ) {
			return false;
		}

		/**
		 * @filter pmproap_user_is_denied - Filter to override whether the user ID is denied for access to the level ID
		 *
		 * @param bool      $is_denied - Whether the $user_id is denied for the specified $level_id
		 * @param int       $user_id - The ID of the User being tested for approval
		 * @param int       $level_id - The ID of the Membership Level the $user_id is being thested for approval
		 * @param array     $user_approval - The approval status information for the user_id/level_id
		 *
		 * @return bool
		 */
		return apply_filters( 'pmproap_user_is_denied', ( 'denied' == $user_approval['status'] ? true : false ), $user_id, $level_id, $user_approval );
	}

	/**
	 * Check if a user is pending
	 */
	public static function isPending( $user_id = null, $level_id = null ) {
		//default to the current user
		if ( empty( $user_id ) ) {
			global $current_user;
			$user_id = $current_user->ID;
		}

		//get approval for this user/level
		$user_approval = self::getUserApproval( $user_id, $level_id );

		//if no array, check if they already had the level
		if ( empty( $user_approval ) || ! is_array( $user_approval ) ) {
			// Check if the user had this level before it was set to require approval.
			if ( ! empty( $level_id ) && self::hasMembershipLevelSansApproval( $level_id, $user_id ) ) {
				return false;
			} else {
				return true;
			}
		}

		/**
		 * @filter pmproap_user_is_pending - Filter to override whether the user ID is pending access to the level ID
		 *
		 * @param bool      $is_pending - Whether the $user_id is pending for the specified $level_id
		 * @param int       $user_id - The ID of the User being tested for approval
		 * @param int       $level_id - The ID of the Membership Level the $user_id is being thested for approval
		 * @param array     $user_approval - The approval status information for the user_id/level_id
		 *
		 * @return bool
		 */
		return apply_filters( 'pmproap_user_is_pending', ( 'pending' == $user_approval['status'] ? true : false ), $user_id, $level_id, $user_approval );
	}

	/**
	 * Get levels that require approval
	 */
	public static function getApprovalLevels() {
		$options = self::getOptions();

		$r = array();

		foreach ( $options as $level_id => $level_options ) {
			if ( $level_options['requires_approval'] ) {
				$r[] = $level_id;
			}
		}
		return $r;
	}

	/**
	 * Get list of approvals
	 */
	public static function getApprovals( $l = false, $s = '', $status = 'pending', $sortby = 'user_registered', $sortorder = 'ASC', $pn = 1, $limit = 15 ) {
		global $wpdb;

		$approval_levels = self::getApprovalLevels();
		if ( empty( $approval_levels ) ) {
			return array();
		}

		$end   = $pn * $limit;
		$start = $end - $limit;

		$sql_parts = array();
		$sql_parts['SELECT'] = "SELECT u.ID, u.user_login, u.user_email, UNIX_TIMESTAMP(u.user_registered) as joindate, mu.membership_id, mu.initial_payment, mu.billing_amount, mu.cycle_period, mu.cycle_number, mu.billing_limit, mu.trial_amount, mu.trial_limit, UNIX_TIMESTAMP(mu.startdate) as startdate, UNIX_TIMESTAMP(mu.enddate) as enddate, m.name as membership FROM $wpdb->users u ";
		$sql_parts['JOIN'] = "LEFT JOIN $wpdb->pmpro_memberships_users mu ON u.ID = mu.user_id LEFT JOIN $wpdb->pmpro_membership_levels m ON mu.membership_id = m.id ";
		$sql_parts['WHERE'] = "WHERE mu.status = 'active' AND mu.membership_id > 0 ";
		$sql_parts['GROUP'] = "";
		$sql_parts['LIMIT'] = "LIMIT $start, $limit";

		if ( ! empty( $status ) && $status != 'all' ) {
			$sql_parts['JOIN'] .= "LEFT JOIN $wpdb->usermeta um ON um.user_id = u.ID AND um.meta_key LIKE CONCAT('pmpro_approval_', mu.membership_id) ";
		}

		if ( ! empty( $s ) ) {
			$sql_parts['WHERE'] .= "AND (u.user_login LIKE '%" . esc_sql( $s ) . "%' OR u.user_email LIKE '%" . esc_sql( $s ) . "%' OR u.display_name LIKE '%" . esc_sql( $s ) . "%') ";
		}

		if ( $l ) {
			$sql_parts['WHERE'] .= "AND mu.membership_id = '" . esc_sql( $l ) . "' ";
		} else {
			$sql_parts['WHERE'] .= "AND mu.membership_id IN(" . implode( ',', array_map( 'intval', $approval_levels ) ) . ") ";
		}

		if ( ! empty( $status ) && $status != 'all' ) {
			$sql_parts['WHERE'] .= "AND um.meta_value LIKE '%\"" . esc_sql( $status ) . "\"%' ";
		}

		if ( $sortby == 'pmpro_approval' ) {
			$sql_parts['ORDER'] = "ORDER BY (um2.meta_value IS NULL) $sortorder ";
		} else {
			$sql_parts['ORDER'] = "ORDER BY $sortby $sortorder ";
		}

		/**
		 * Filters SQL parts for the query to fetch all users pending approval.
		 *
		 * @since
		 *
		 * @param array  $sql_parts The current SQL query parts
		 * @param int    $l         Level ID
		 * @param string $s         Search string
		 * @param string $status    Approval status
		 * @param string $sortby    Sort by
		 * @param string $sortby    Sort order
		 * @param int    $pn        Results page number
		 * @param int    $limit     Number of results per page limit
		 *
		 */
		$sql_parts = apply_filters(
			'pmpro_approvals_pending_approvals_sql_parts',
			$sql_parts,
			$l,
			$s,
			$status,
			$sortby,
			$sortorder ,
			$pn,
			$limit
		);

		$sqlQuery = $sql_parts['SELECT'] . $sql_parts['JOIN'] . $sql_parts['WHERE'] . $sql_parts['GROUP'] . $sql_parts['ORDER'] . $sql_parts['LIMIT'];

		/**
		 * Filters final SQL string for the query to fetch all users pending approval.
		 *
		 * @since
		 *
		 * @param array  $sqlQuery  The current SQL query
		 * @param int    $l         Level ID
		 * @param string $s         Search string
		 * @param string $status    Approval status
		 * @param string $sortby    Sort by
		 * @param string $sortby    Sort order
		 * @param int    $pn        Results page number
		 * @param int    $limit     Number of results per page limit
		 *
		 */
		$sqlQuery = apply_filters(
			'pmpro_approvals_pending_approvals_sql',
			$sqlQuery,
			$l,
			$s,
			$status,
			$sortby,
			$sortorder ,
			$pn,
			$limit
		);

		$theusers = $wpdb->get_results( $sqlQuery ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Strings are esc_sql()'d and quoted, IDs intval()'d, sort values whitelisted by the caller; PMPro custom table.

		return $theusers;
	}

	/**
	 * Check whether any directory level requires approval.
	 *
	 * @param array $level_ids Level IDs included in the directory. Empty means all levels.
	 * @return bool
	 */
	private static function directory_needs_approval_check( $level_ids ) {
		if ( empty( $level_ids ) ) {
			$level_ids = wp_list_pluck( pmpro_getAllLevels( true ), 'id' );
		}

		foreach ( $level_ids as $level_id ) {
			if ( self::requiresApproval( (int) $level_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hooks into the BuddyPress member directory.
	 * Hide the user if they are pending/denied.
	 * 
	 * @since 1.5
	 */
	public static function buddypress_sql( $sql_parts, $levels_included ) {
		if ( ! self::directory_needs_approval_check( $levels_included ) ) {
			return $sql_parts;
		}

		global $wpdb;

		$sql_parts['JOIN'] .= " LEFT JOIN {$wpdb->usermeta} umm 
			ON umm.meta_key = CONCAT('pmpro_approval_', m.membership_id) 
			AND umm.meta_key != 'pmpro_approval_log' 
			AND m.user_id = umm.user_id ";

		$sql_parts['WHERE'] .= " AND ( umm.meta_value LIKE '%approved%' OR umm.meta_value IS NULL ) ";
	
		return $sql_parts;
	}

	/**
	 * Approve a member.
	 *
	 * @param int  $user_id  The user ID.
	 * @param int  $level_id The Level ID.
	 * @param bool $force    Whether to force the appproval.
	 */
	public static function approveMember( $user_id, $level_id = null, $force = false ) {
		global $current_user, $msg, $msgt;

		//make sure they have permission
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'pmpro_approvals' ) && ! $force ) {
			$msg  = -1;
			$msgt = __( 'You do not have permission to perform approvals.', 'pmpro-approvals' );

			return false;
		}

		// get user's current level if none given.
		if ( empty( $level_id ) ) {
			_doing_it_wrong( __FUNCTION__, esc_html__( 'No level ID given. Please pass a level ID to approveMember().', 'pmpro-approvals' ), '1.5' );
			$user_level = pmpro_getMembershipLevelForUser( $user_id );
			$level_id   = $user_level->id;
		}

		do_action( 'pmpro_approvals_before_approve_member', $user_id, $level_id );

		// update user meta to save timestamp and user who approved.
		update_user_meta(
			$user_id, 'pmpro_approval_' . $level_id, array(
				'status'    => 'approved',
				'timestamp' => current_time( 'timestamp' ),
				'who'       => $current_user->ID,
				'approver'  => $current_user->user_login,
			)
		);

		// delete the approval count cache.
		delete_transient( 'pmpro_approvals_approval_count' );

		// update statuses/etc.
		$msg  = 1;
		$msgt = __( 'Member was approved.', 'pmpro-approvals' );

		/**
		 * Potentially skip emails sent to admin/member.
		 *
		 * Skip sending if value is false.
		 *
		 * @since 1.3.5
		 *
		 * @param boolean true to skip email, false to to not (default false)
		 * @param int     $user_id  The user ID to approve.
		 * @param int     $level_id The level ID to approve.
		 * @param boolean $force Whether the approval was forced.
		 */
		$send_emails = apply_filters( 'pmpro_approvals_after_approve_member_send_emails', true, $user_id, $level_id, $force );

		if ( $send_emails ) {
			// send email to user and admin.
			$approval_email = new PMPro_Approvals_Email();
			$approval_email->sendMemberApproved( $user_id, $level_id );
			$approval_email->sendAdminApproval( $user_id, null, $level_id );
		}
		
		self::updateUserLog( $user_id, $level_id );

		do_action( 'pmpro_approvals_after_approve_member', $user_id, $level_id );

		return true;
	}

	/**
	 * Deny a member
	 */
	public static function denyMember( $user_id, $level_id ) {
		global $current_user, $msg, $msgt;

		//make sure they have permission
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'pmpro_approvals' ) ) {
			$msg  = -1;
			$msgt = __( 'You do not have permission to perform approvals.', 'pmpro-approvals' );

			return false;
		}

		//get user's current level if none given
		if ( empty( $level_id ) ) {
			_doing_it_wrong( __FUNCTION__, esc_html__( 'No level ID given. Please pass a level ID to denyMember().', 'pmpro-approvals' ), '1.5' );
			$user_level = pmpro_getMembershipLevelForUser( $user_id );
			$level_id   = $user_level->id;
		}

		do_action( 'pmpro_approvals_before_deny_member', $user_id, $level_id );

		//update user meta to save timestamp and user who approved
		update_user_meta(
			$user_id, 'pmpro_approval_' . $level_id, array(
				'status'    => 'denied',
				'timestamp' => time(),
				'who'       => $current_user->ID,
				'approver'  => $current_user->user_login,
			)
		);

		//delete the approval count cache
		delete_transient( 'pmpro_approvals_approval_count' );

		//update statuses/etc
		$msg  = 1;
		$msgt = __( 'Member was denied.', 'pmpro-approvals' );

		// Send email to member and admin.
		$denied_email = new PMPro_Approvals_Email();
		$denied_email->sendMemberDenied( $user_id, $level_id );
		$denied_email->sendAdminDenied( $user_id, null, $level_id );

		self::updateUserLog( $user_id, $level_id );

		do_action( 'pmpro_approvals_after_deny_member', $user_id, $level_id );

		return true;

	}

	/**
	 * Reset a member to pending approval status
	 */
	public static function resetMember( $user_id, $level_id ) {
		global $current_user, $msg, $msgt;

		//make sure they have permission
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'pmpro_approvals' ) ) {
			$msg  = -1;
			$msgt = __( 'You do not have permission to perform approvals.', 'pmpro-approvals' );

			return false;
		}

		//get user's current level if none given
		if ( empty( $level_id ) ) {
			_doing_it_wrong( __FUNCTION__, esc_html__( 'No level ID given. Please pass a level ID to resetMember().', 'pmpro-approvals' ), '1.5' );
			$user_level = pmpro_getMembershipLevelForUser( $user_id );
			$level_id   = $user_level->id;
		}

		do_action( 'pmpro_approvals_before_reset_member', $user_id, $level_id );

		update_user_meta(
			$user_id, 'pmpro_approval_' . $level_id, array(
				'status'    => 'pending',
				'timestamp' => current_time( 'timestamp' ),
				'who'       => $current_user->ID,
				'approver'  => $current_user->user_login,
			)
		);
		
		//delete the approval count cache
		delete_transient( 'pmpro_approvals_approval_count' );

		$msg  = 1;
		$msgt = __( 'Approval reset.', 'pmpro-approvals' );

		self::updateUserLog( $user_id, $level_id );

		do_action( 'pmpro_approvals_after_reset_member', $user_id, $level_id );

		return true;

	}

	/**
	 * Set approval status to pending for new members
	 */
	public static function pmpro_before_change_membership_level( $level_id, $user_id, $old_levels, $cancel_level ) {

		// Let the `after_all_membership_level_changes` function handle cleanup instead.
		if ( ! empty( $cancel_level ) ) {
			return;
		}

		//check if level requires approval, if not stop executing this function and don't send email.
		if ( ! self::requiresApproval( $level_id ) ) {
			return;
		}

		//if they are already approved, keep them approved
		if ( self::isApproved( $user_id, $level_id ) ) {
			return;
		}

		//if they are denied, keep them denied (we're blocking checkouts elsewhere, so this is an admin change/etc)
		if ( self::isDenied( $user_id, $level_id ) ) {
			return;
		}

		//if this is their current level, assume they were grandfathered in and leave it alone
		if ( pmpro_hasMembershipLevel( $level_id, $user_id ) ) {
			return;
		}

		//else, we need to set their status to pending
		update_user_meta(
			$user_id, 'pmpro_approval_' . $level_id, array(
				'status'    => 'pending',
				'timestamp' => current_time( 'timestamp' ),
				'who'       => '',
				'approver'  => '',
			)
		);
		
		//delete the approval count cache
		delete_transient( 'pmpro_approvals_approval_count' );
	}

	/**
	 * Send an email to an admin when a user has signed up for a membership level that requires approval.
	 */
	public static function pmpro_after_change_membership_level( $level_id, $user_id ) {

		//check if level requires approval, if not stop executing this function and don't send email.
		if ( ! self::requiresApproval( $level_id ) ) {
			return;
		}
		
		//if they are already approved, keep them approved
		if ( self::isApproved( $user_id, $level_id ) ) {
			return;
		}

		//during checkout, wait until user fields are saved so they can be included in the email.
		//the shutdown hook covers checkouts that stop before pmpro_after_checkout.
		if ( did_action( 'pmpro_checkout_before_change_membership_level' ) > did_action( 'pmpro_after_checkout' ) ) {
			self::$pending_admin_emails[] = array( $user_id, $level_id );
			add_action( 'pmpro_after_checkout', array( 'PMPro_Approvals', 'send_pending_admin_emails' ), 20 );
			add_action( 'shutdown', array( 'PMPro_Approvals', 'send_pending_admin_emails' ) );
			return;
		}

		//send email to admin that a new member requires approval.
		$email = new PMPro_Approvals_Email();
		$email->sendAdminPending( $user_id, null, $level_id );
	}

	/**
	 * Send admin pending approval emails that were held until checkout finished.
	 *
	 * @since 1.8.3
	 */
	public static function send_pending_admin_emails() {
		$pending_admin_emails       = self::$pending_admin_emails;
		self::$pending_admin_emails = array();

		foreach ( $pending_admin_emails as $pending ) {
			list( $user_id, $level_id ) = $pending;
			if ( ! self::hasMembershipLevelSansApproval( $level_id, $user_id ) || self::isApproved( $user_id, $level_id ) ) {
				continue;
			}

			$email = new PMPro_Approvals_Email();
			$email->sendAdminPending( $user_id, null, $level_id );
		}
	}

	/**
	 * When a user loses a level, check if the level was pending approval. If so, clean up approval data.
	 *
	 * @since 1.6.4
	 *
	 * @param array $old_user_levels array of user_id => array( old_level_objs )
	 */
	public static function pmpro_after_all_membership_level_changes( $old_user_levels ) {

		// Loop through old levels
		foreach ( $old_user_levels as $user_id => $old_levels ) {
			// Get the IDs of the user's old levels.
			$old_level_ids = wp_list_pluck( $old_levels, 'id' );
	
			// Get the new level for this user.
			$current_levels    = pmpro_getMembershipLevelsForUser( $user_id );
			$current_level_ids = wp_list_pluck( $current_levels, 'id' );
	
			// Get the levels that the user removed.
			$removed_level_ids = array_diff( $old_level_ids, $current_level_ids );
	
			// Check if the removed level IDs were pending approval. If so, try to clean up approval data.
			foreach ( $removed_level_ids as $removed_level_id ) {
				if ( self::isPending( $user_id, $removed_level_id ) ) {
					self::clearApprovalData( $user_id, $removed_level_id );
				}
			}
		}
	}

	/**
	 * Filter the header message for the no access message.
	 *
	 * @since 1.6.2
	 *
	 * @param string $header The header message for the no access message.
	 * @return string The filtered header message for the no access message.
	 */
	public static function pmpro_no_access_message_header( $header ) {
		global $current_user;

		// We are running PMPro v3.1+, so make sure that deprecated filters don't run later.
		remove_filter( 'pmpro_non_member_text_filter', array( 'PMPro_Approvals', 'pmpro_non_member_text_filter' ), 10 );

		// If a user does not have a membership level, return default text.
		$user_levels = pmpro_getMembershipLevelsForUser( $current_user->ID );
		if ( empty( $user_levels ) ) {
			return $header;
		}

		// Loop through all user levels and check if any are pending approval or denied.
		foreach ( $user_levels as $user_level ) {
			if ( ! self::requiresApproval( $user_level->id ) ) {
				continue;
			}

			if ( self::isPending( $current_user->ID, $user_level->id ) ) {
				return __( 'Membership Pending Approval', 'pmpro-approvals' );
			} elseif ( self::isDenied( $current_user->ID, $user_level->id ) ) {
				return __( 'Membership Denied', 'pmpro-approvals' );
			}
		}

		return $header;
	}

	/**
	 * Show a different message for users that have their membership awaiting approval.
	 */
	public static function pmpro_non_member_text_filter( $text ) {
		global $current_user;

		//if a user does not have a membership level, return default text.
		$user_levels = pmpro_getMembershipLevelsForUser( $current_user->ID );
		if ( empty( $user_levels ) ) {
			return $text;
		} else {
			// Loop through all user levels and check if any are pending approval or denied.
			foreach ( $user_levels as $user_level ) {
				if ( ! self::requiresApproval( $user_level->id ) ) {
					continue;
				}

				if ( self::isPending( $current_user->ID, $user_level->id ) ) {
					return '<p>' . esc_html__( 'Your membership requires approval before you are able to view this content.', 'pmpro-approvals' ) . '</p>';
				} elseif ( self::isDenied( $current_user->ID, $user_level->id ) ) {
					return '<p>' . esc_html__( 'Your membership application has been denied. Contact the site owners if you believe this is an error.', 'pmpro-approvals' ) . '</p>';
				}
			}
		}
		return $text;
	}

	/**
	 * Add Approvals status to a level card on the Account Page. (PMPro 3.4+)
	 *
	 * @param object $level The membership level for the card being rendered.
	 */
	public static function pmpro_account_membership_level_status( $level ) {
		// Only levels that require approval have a status to show.
		if ( empty( $level ) || ! self::requiresApproval( $level->ID ) ) {
			return;
		}

		// Only show the status if it's pending or denied. Approved is the default and doesn't need to be shown.
		if ( self::isDenied( null, $level->ID ) ) {
			$status_class = 'pmpro_tag-error';
			$status_label = __( 'Denied', 'pmpro-approvals' );
		} elseif ( self::isPending( null, $level->ID ) ) {
			$status_class = 'pmpro_tag-alert';
			$status_label = __( 'Pending', 'pmpro-approvals' );
		} else {
			// Approved (or no status to show).
			return;
		}

		echo '<p class="pmpro_account-membership-approval">';
		echo '<span class="pmpro_tag ' . esc_attr( $status_class ) . '">';
		printf(
			/* translators: %s: Membership approval status, e.g. Pending or Denied */
			esc_html__( '%s Approval', 'pmpro-approvals' ),
			esc_html( $status_label )
		);
		echo '</span></p>';
	}

	/**
	 * Add the approval membership level template
	 */
	public static function pmpro_membershiplevels_template_level( $level, $template ) {
		if ( $template === 'approvals' ) {
			$level->billing_amount = NULL;
			$level->trial_amount = NULL;
			$level->initial_payment = NULL;
			$level->billing_limit = NULL;
			$level->trial_limit = NULL;
			$level->expiration_number = NULL;
			$level->expiration_period = NULL;
			$level->cycle_number = 1;
			$level->cycle_period = 'Month';
		}
		return $level;
	}

	/**
	 * Custom confirmation message for levels that requires approval.
	 */
	public static function pmpro_confirmation_message( $confirmation_message, $pmpro_invoice ) {

		global $current_user, $wpdb;

		// Try to get the membership ID for the confirmation.
		if ( ! empty( $pmpro_invoice ) ) {
			$membership_id = $pmpro_invoice->membership_id;
		} elseif ( empty( $pmpro_invoice ) && ! empty( $_REQUEST['level' ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; used to display the confirmation message.
			$membership_id = (int) $_REQUEST['level']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; used to display the confirmation message.
		} else {
			$membership_id = $current_user->membership_level->ID;
		}

		$approval_status = self::getUserApprovalStatus( $current_user->ID, $membership_id );

		//if current level does not require approval keep confirmation message the same.
		if ( ! self::requiresApproval( $membership_id ) ) {
			return $confirmation_message;
		}

		// Get the specific membership level object for this confirmation.
		$membership = pmpro_getSpecificMembershipLevelForUser( $current_user->ID, $membership_id );

		$email_confirmation = self::getEmailConfirmation( $current_user->ID );

		if ( ! $email_confirmation ) {
			$approval_status = __( 'pending', 'pmpro-approvals' );
		}

		$membership_name = $membership ? $membership->name : '';
		$confirmation_message = '<p>' . sprintf( __( 'Thank you for your membership to %1$s. Your %2$s membership status is: <b>%3$s</b>.', 'pmpro-approvals' ), get_bloginfo( 'name' ), $membership_name, $approval_status ) . '</p>';

		// Check instructions. $pmpro_invoice should not be empty when reaching here.
		if ( ! empty( $pmpro_invoice ) && $pmpro_invoice->gateway == "check" && ! pmpro_isLevelFree( $pmpro_invoice->membership_level ) ) {
			$confirmation_message .= '<div class="pmpro_payment_instructions">' . wpautop( wp_unslash( get_option("pmpro_instructions") ) ) . '</div>';
		}

		/**
		 * Filter to show the confirmation message for levels that require approval.
		 * @param bool $show Whether to show the confirmation message or not.
		 * @param int $membership_id The membership ID for the current view.
		 * @since 1.6.2
		 */
		if ( apply_filters( 'pmpro_approvals_show_level_confirmation_message', false, $pmpro_invoice->membership_id ) ) {
			// Add the level confirmation message if set.
			$level_message = $wpdb->get_var("SELECT confirmation FROM $wpdb->pmpro_membership_levels WHERE id = '" . intval( $pmpro_invoice->membership_id ) . "' LIMIT 1"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- PMPro custom table; ID is cast with intval().

			if ( ! empty( $level_message ) ) {
				$confirmation_message .= wpautop( stripslashes( $level_message ) );
			}
		}
		
		$confirmation_message .= '<p>' . sprintf( __( 'Below are details about your membership account and a receipt for your initial membership invoice. A welcome email with a copy of your initial membership invoice has been sent to %s.', 'pmpro-approvals' ), $current_user->user_email ) . '</p>';

		return $confirmation_message;
	}

	/**
	 * Add email templates support for PMPro Edit Email Templates Add-on.
	 */
	public static function pmproet_templates( $pmproet_email_defaults ) {

		//Add admin emails to the PMPro Edit Email Templates Add-on list.
		$pmproet_email_defaults['admin_approved'] = array(
			'subject'     => __( 'A user has been approved for !!membership_level_name!!', 'pmpro-approvals' ),
			'description' => __( 'Approvals - Approved Email (admin)', 'pmpro-approvals' ),
			'body'        => file_get_contents( PMPRO_APP_DIR . '/email/admin_approved.html' ),
		);

		$pmproet_email_defaults['admin_denied'] = array(
			'subject'     => __( 'A user has been denied for !!membership_level_name!!', 'pmpro-approvals' ),
			'description' => __( 'Approvals - Denied Email (admin)', 'pmpro-approvals' ),
			'body'        => file_get_contents( PMPRO_APP_DIR . '/email/admin_denied.html' ),
		);

		$pmproet_email_defaults['admin_notification_approval'] = array(
			'subject'     => __( 'A user requires approval', 'pmpro-approvals' ),
			'description' => __( 'Approvals - Requires Approval (admin)', 'pmpro-approvals' ),
			'body'        => file_get_contents( PMPRO_APP_DIR . '/email/admin_notification.html' ),
		);


		//Add user emails to the PMPro Edit Email Templates Add-on list.
		$pmproet_email_defaults['application_approved'] = array(
			'subject'     => __( 'Your membership to !!sitename!! has been approved.', 'pmpro-approvals' ),
			'description' => __( 'Approvals - Approved Email', 'pmpro-approvals' ),
			'body'        => file_get_contents( PMPRO_APP_DIR . '/email/application_approved.html' ),
		);

		$pmproet_email_defaults['application_denied'] = array(
			'subject'     => __( 'Your membership to !!sitename!! has been denied.', 'pmpro-approvals' ),
			'description' => __( 'Approvals - Denied Email', 'pmpro-approvals' ),
			'body'        => file_get_contents( PMPRO_APP_DIR . '/email/application_denied.html' ),
		);

		return $pmproet_email_defaults;
	}

	/**
	 * Adjust default emails to show that the user is pending.
	 */
	public static function pmpro_email_filter( $email ) {

		//build an array to hold the email templates to adjust if a level is pending. (User templates only.)
		$email_templates = array( 'checkout_free', 'checkout_check', 'checkout_express', 'checkout_freetrial', 'checkout_paid', 'checkout_trial' );

		//if the level requires approval and is in the above array.
		if ( in_array( $email->template, $email_templates ) && self::requiresApproval( $email->data['membership_id'] ) ) {

			//Change the body text to show pending by default.
			$email->body = str_replace( 'Your membership account is now active.', __( 'Your membership account is now pending. You will be notified once your account has been approved/denied.', 'pmpro-approvals' ), $email->body );

		}

		return $email;

	}

	/**
	 * Include user fields in the admin approval emails automatically.
	 *
	 * @since 1.6.5
	 * 
	 * @param object $email The email object.
	 */
	public static function pmpro_include_user_fields_in_approvals_emails( $email ) {

		// Make sure that the PMPro_Field_Group class exists to add the extra fields.
		if ( ! class_exists( 'PMPro_Field_Group' ) ) {
			return $email;
		}

		// Bail if we don't have an $email object or the template is missing from the object.
		if ( empty( $email ) || ! is_object( $email ) || ! isset( $email->template ) ) {
			return $email;
		}

		// If the email is an admin email, include user fields for all Approval emails.
		if ( ! in_array( $email->template, array( 'admin_approved', 'admin_denied', 'admin_notification_approval', 'admin_approved_admin', 'admin_denied_admin', 'admin_notification_approval_admin' ) ) ) {
			return $email;
		}

		// Get the user_id from the email
		$user = ! empty( $email->data['member_email'] ) ? get_user_by( 'email', $email->data['member_email'] ) : false;
		$user_id = $user ? $user->ID : 0;
		$level_id = ! empty( $email->data['membership_id'] ) ? (int) $email->data['membership_id'] : 0;

		if ( ! empty( $user_id ) ) {
			//add to bottom of email
			$field_groups = PMPro_Field_Group::get_all();
			if ( ! empty( $field_groups ) ) {
				$fields_content = "<p>" . esc_html__( 'Extra Fields:', 'pmpro-approvals' ) . "<br />";
				$added_field = false;
				// Loop through all the field groups.
				foreach( $field_groups as $group_name => $group ) {
					// Loop through the group's checkout fields for the email's level.
					foreach( $group->get_fields() as $field ) {
						if ( in_array( $field->profile, array( 'only', 'only_admin' ), true ) ) {
							continue;
						}
						if ( ! empty( $field->levels ) && ! in_array( $level_id, $field->levels, true ) ) {
							continue;
						}
						$fields_content .= "- " . esc_html( $field->label ) . ": ";
						$fields_content .= $field->displayValue( get_user_meta( $user_id, $field->meta_key, true), false );
						$fields_content .= "<br />";
						$added_field = true;
					}
				}

				$fields_content .= "</p>";
				if ( $added_field ) {
					$email->body .= $fields_content;
				}
			}
		}

		return $email;
	}

	/**
	 * Output the Email Confirmation column header on the approvals list.
	 * Only shown when the Email Confirmation Add On is active.
	 *
	 * @since 1.8
	 */
	public static function email_confirmation_column_header( $approval_users = null ) {
		if ( ! function_exists( 'pmproec_load_plugin_text_domain' ) ) {
			return;
		}
		echo '<th>' . esc_html__( 'Email Confirmation', 'pmpro-approvals' ) . '</th>';
	}

	/**
	 * Output the Email Confirmation column cell on the approvals list.
	 * Only shown when the Email Confirmation Add On is active.
	 *
	 * @since 1.8
	 *
	 * @param WP_User $user_data The user for this row.
	 */
	public static function email_confirmation_column_body( $user_data ) {
		if ( ! function_exists( 'pmproec_load_plugin_text_domain' ) ) {
			return;
		}

		echo '<td data-colname="' . esc_attr__( 'Email Confirmation', 'pmpro-approvals' ) . '">';

		if ( self::getEmailConfirmation( $user_data->ID ) ) {
			echo '<span class="pmpro_tag pmpro_tag-success">' . esc_html__( 'Confirmed', 'pmpro-approvals' ) . '</span>';
		} else {
			echo '<span class="pmpro_tag pmpro_tag-alert">' . esc_html__( 'Not Confirmed', 'pmpro-approvals' ) . '</span>';
		}

		echo '</td>';
	}

	/**
	 * Register the Approvals panel on the PMPro Member Edit screen.
	 *
	 * @since 1.8
	 *
	 * @param array $panels The member edit panels.
	 * @return array
	 */
	public static function add_member_edit_panel( $panels ) {
		if ( ! class_exists( 'PMPro_Member_Edit_Panel' ) ) {
			return $panels;
		}

		require_once dirname( __FILE__ ) . '/classes/class-pmpro-approvals-member-edit-panel.php';
		$panels[] = new PMPro_Approvals_Member_Edit_Panel();

		return $panels;
	}

	//Approve members from edit profile in WordPress.
	public static function show_user_profile_status( $user ) {
		// The PMPro Member Edit screen shows the dedicated Approvals panel instead, so
		// don't duplicate the approval information in the user-info panel there.
		if ( ! empty( $_REQUEST['page'] ) && 'pmpro-member' === sanitize_key( wp_unslash( $_REQUEST['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
			return;
		}

		//show info
		?>
		<table id="pmpro_approvals_status_table" class="form-table">
			<tr>
				<th><?php esc_html_e( 'Approval Statuses', 'pmpro-approvals' ); ?></th>
				<td>
					<?php
					// Build a direct link to each approval application (user + level) the member has.
					$application_links = array();
					$user_levels       = pmpro_getMembershipLevelsForUser( $user->ID );
					if ( ! empty( $user_levels ) ) {
						foreach ( $user_levels as $user_level ) {
							if ( ! self::requiresApproval( $user_level->id ) ) {
								continue;
							}
							$view_url = add_query_arg(
								array(
									'page'    => 'pmpro-approvals',
									'user_id' => (int) $user->ID,
									'l'       => (int) $user_level->id,
								),
								admin_url( 'admin.php' )
							);
							$application_links[] = sprintf(
								'<a href="%1$s">%2$s</a>',
								esc_url( $view_url ),
								/* translators: %s: membership level name */
								esc_html( sprintf( __( 'View %s Application', 'pmpro-approvals' ), $user_level->name ) )
							);
						}
					}

					if ( ! empty( $application_links ) ) {
						foreach ( $application_links as $application_link ) {
							echo '<p>' . $application_link . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						}
					} else {
						// No approval-required levels for this member; link to the full approvals list filtered to them.
						$approvals_admin_url = add_query_arg(
							array(
								'page'   => 'pmpro-approvals',
								's'      => $user->display_name,
								'status' => 'all',
							),
							admin_url( 'admin.php' )
						);
						?>
						<p>
							<a href="<?php echo esc_url( $approvals_admin_url ); ?>"><?php esc_html_e( 'Manage Approval Statuses', 'pmpro-approvals' ); ?></a>
						</p>
						<?php
					}
					?>
				</td>
			</tr>
			<?php
			//only show user approval log if user can edit or has pmpro_approvals.
			if ( current_user_can( 'edit_users' ) || current_user_can( 'pmpro_approvals' ) ) {
			?>
			<tr>
				<th><?php esc_html_e( 'User Approval Log', 'pmpro-approvals' ); ?></th>
					<td>
					<?php
					echo wp_kses_post( self::showUserLog( $user->ID ) );
					?>
					</td>
			</tr>

			<?php } ?>
		</table>
		<?php
	}

	/**
	 * Clear database data if the user changes their level while pending.
	 * @since 1.4
	 */
	public static function clearApprovalData( $user_id, $level_id = NULL, $force = NULL, $status = 'pending' ) {

		// try to get the current user level.
		if ( empty( $level_id ) ) {
			_doing_it_wrong( __FUNCTION__, 'The $level_id parameter is required.', '1.5' );
			$user_level = pmpro_getMembershipLevelForUser( $user_id );
			$level_id   = $user_level->id;
		}

		do_action( 'pmpro_approvals_before_cleaned_approval_meta', $user_id, $level_id );
		
		// If force set to true, we can delete all approval data for the user when they cancel their level.
		if ( $force && $level_id == 0 ) {
			delete_user_meta( $user_id, 'pmpro_approval_' . $level_id );
			delete_user_meta( $user_id, 'pmpro_approval_log' );
		} else {
			// Get user meta and only remove the approval where status is pending.
			$approval_status = get_user_meta( $user_id, 'pmpro_approval_' . $level_id );
			foreach( $approval_status as $key => $data ) {
				// Remove this from the approvals array.
				if ( $data['status'] === $status ) {
					unset( $approval_status[$key] );
				}
			}
			
			// Let's clean up the user meta table a bit more smartly if they have no data pending/approved etc.
			if ( is_array( $approval_status ) && empty( $approval_status[0] ) ) {
				delete_user_meta( $user_id, 'pmpro_approval_' . $level_id );
			} else {
				update_user_meta( $user_id, 'pmpro_approval_' . $level_id, $approval_status );
			}

		}

		delete_transient( 'pmpro_approvals_approval_count' );

		do_action( 'pmpro_approvals_after_cleaned_approval_meta', $user_id, $level_id );
		// If we made it here, let's assume it worked okay
		return true;

	}

	/**
	 * Code generates user log for all users that require approval.
	 * @since 1.0.2
	 */
	public static function updateUserLog( $user_id, $level_id ) {

		//get user's approval status
		$users_approval_information = get_user_meta( $user_id, 'pmpro_approval_' . $level_id, true );

		$data = get_user_meta( $user_id, 'pmpro_approval_log', true );

		if ( ! array( $data ) || empty( $data ) ) {
			$data = array();
		}

		// Include the membership level that was handled in the log entry.
		$level      = pmpro_getLevel( $level_id );
		/* translators: %d: membership level ID */
		$level_name = ! empty( $level->name ) ? $level->name : sprintf( __( 'level #%d', 'pmpro-approvals' ), $level_id );

		$data[] = sprintf(
			/* translators: 1: approval status, 2: membership level name, 3: approver login, 4: date */
			__( '%1$s for %2$s by %3$s on %4$s', 'pmpro-approvals' ),
			$users_approval_information['status'],
			$level_name,
			$users_approval_information['approver'],
			date_i18n( get_option( 'date_format' ), $users_approval_information['timestamp'] )
		);

		update_user_meta( $user_id, 'pmpro_approval_log', $data );

		return true;

	}

	/**
	 * Show the user's approval log in <ul> form
	 * @since 1.0.2
	 */
	public static function showUserLog( $user_id = null ) {

		//If no user ID is available revert back to current user ID.
		if ( empty( $user_id ) ) {
			global $current_user;
			$user_id = $current_user->ID;
		}

		// Get the approval log array meta.
		$approval_log_meta = get_user_meta( $user_id, 'pmpro_approval_log', true );

		if ( ! empty( $approval_log_meta ) ) {

			$approval_log = array_reverse( $approval_log_meta );

			// Create a variable to generate the unordered list and populate according to meta.
			$generated_list = '<ul id="pmpro-approvals-log">';

			foreach ( $approval_log as $key => $value ) {
				$generated_list .= '<li><pre>' . esc_html( $value ) . '</pre></li>';
			}

			$generated_list .= '</ul>';

		} else {
			$generated_list = __( 'No approval history found.', 'pmpro-approvals' );
		}

		return $generated_list;
	}

	/**
	 * Mark the approval user meta as protected.
	 *
	 * This covers the approval log and each level's approval status
	 * (pmpro_approval_{level_id}). Both are internal data that this Add On
	 * shows through its own screens. WordPress, PMPro and other plugins check
	 * this before showing or editing a user's meta.
	 *
	 * @since 1.8.4
	 *
	 * @param bool   $protected Whether the meta key is protected.
	 * @param string $meta_key  The meta key.
	 * @param string $meta_type The type of object the meta is for, such as post or user.
	 * @return bool
	 */
	public static function is_protected_meta( $protected, $meta_key, $meta_type ) {
		if ( 'user' === $meta_type && 0 === strpos( $meta_key, 'pmpro_approval_' ) ) {
			return true;
		}
		return $protected;
	}

	/**
	 * Calculate how many members are currently pending, approved or denied.
	 * @return (int) Numeric value of members.
	 * @since 1.0.2
	 */
	public static function getApprovalCount( $approval_status = null, $l = false, $s = '' ) {

		global $wpdb, $menu, $submenu;

		// Default to pending status.
		if ( empty( $approval_status ) ) {
			$approval_status = 'pending';
		}

		// Check for a cached value in the transient.
		$number_of_users = get_transient( 'pmpro_approvals_approval_count' );
		
		// If get_transient above returns false, set to an empty array.
		if ( ! $number_of_users ) {
			$number_of_users = array();
		}
		
		// If we don't have this value  or we're filtering, get all users with 'pending' status.
		if ( ! isset( $number_of_users[$approval_status] ) || ! empty( $l ) || ! empty( $s ) ) {

			if ( empty( $l ) ) {
				$approval_levels = self::get_all_approval_level_ids(); // Get level ID's that require approvals only and search against those.
			} else {
				$approval_levels = array( intval( $l ) ); // Search against specific level ID only.
			}

			// return 0 if no levels require approval.
			if ( empty( $approval_levels ) ) {
				return 0;
			}

			$sql_parts = array();
			$sql_parts['SELECT'] = "SELECT COUNT(mu.user_id) as count FROM $wpdb->pmpro_memberships_users mu ";
			$sql_parts['JOIN'] = "LEFT JOIN $wpdb->usermeta um ON um.user_id = mu.user_id AND um.meta_key LIKE CONCAT('pmpro_approval_', mu.membership_id) ";
			$sql_parts['WHERE'] = "WHERE mu.status = 'active' AND mu.membership_id IN (" . implode( ',', array_map( 'intval', $approval_levels ) ) . ") ";
			// 'all' counts every member in an approval-required level, regardless of approval status.
			if ( 'all' !== $approval_status ) {
				$sql_parts['WHERE'] .= "AND um.meta_value LIKE '%" . esc_sql( $approval_status ) . "%' ";
			}
			$sql_parts['GROUP'] = "";
			$sql_parts['ORDER'] = "";
			$sql_parts['LIMIT'] = "";

			// If filtering by search string.
			if ( ! empty( $s ) ) {
				$sql_parts['JOIN']  .= "LEFT JOIN $wpdb->users u ON u.ID = mu.user_id ";
				$sql_parts['WHERE'] .= "AND (u.user_login LIKE '%" . esc_sql( $s ) . "%' OR u.user_email LIKE '%" . esc_sql( $s ) . "%' OR u.display_name LIKE '%" . esc_sql( $s ) . "%') ";
			}

			/**
			 * Filters SQL parts for the query to get pending approvals count.
			 *
			 * @since
			 *
			 * @param array  $sql_parts       The current SQL query parts
			 * @param string $approval_status Approval status
			 * @param int    $l               Level ID
			 * @param string $s               Search string
			 */
			$sql_parts = apply_filters(
				'pmpro_approvals_approval_count_sql_parts',
				$sql_parts,
				$approval_status,
				$l,
				$s
			);

			$sqlQuery = $sql_parts['SELECT'] . $sql_parts['JOIN'] . $sql_parts['WHERE'] . $sql_parts['GROUP'] . $sql_parts['ORDER'] . $sql_parts['LIMIT'];

			/**
			 * Filters final SQL string for the query to get pending approvals count.
			 *
			 * @since
			 *
			 * @param array  $sql_parts       The current SQL query parts
			 * @param string $approval_status Approval status
			 * @param int    $l               Level ID
			 * @param string $s               Search string
			*
			*/
			$sqlQuery = apply_filters(
				'pmpro_approvals_approval_count_sql',
				$sqlQuery,
				$approval_status,
				$l,
				$s
			);

			$results         = $wpdb->get_results( $sqlQuery ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Strings are esc_sql()'d and quoted, IDs intval()'d; PMPro custom table.

			if ( ! $results ) {
				$number_of_users[$approval_status] = 0;
			} else {
				$number_of_users[$approval_status] = (int) $results[0]->count;
			}

			// Only set transient if we're not filtering by level or search.
			if ( empty( $l ) && empty( $s ) ) {
				set_transient( 'pmpro_approvals_approval_count', $number_of_users, 3600*24 );
			}
		}

		return $number_of_users[$approval_status];
	}

	/**
	 * Call pmpro_hasMembershipLevel without our filters enabled
	 */
	public static function hasMembershipLevelSansApproval( $level_id = null, $user_id = null ) {
		//unhook our stuff
		remove_filter( 'pmpro_has_membership_level', array( 'PMPro_Approvals', 'pmpro_has_membership_level' ), 10, 3 );

		//ask PMPro
		$r = pmpro_hasMembershipLevel( $level_id, $user_id );

		//hook our stuff back up
		add_filter( 'pmpro_has_membership_level', array( 'PMPro_Approvals', 'pmpro_has_membership_level' ), 10, 3 );

		return $r;
	}

	/**
	 * Integration with Email Confirmation Add On.
	 * call this function to see if the user's email has been confirmed.
	 * @return boolean
	 */
	public static function getEmailConfirmation( $user_id ) {

		if ( ! function_exists( 'pmproec_load_plugin_text_domain' ) ) {
			return true;
		}

		$status             = array( 'validated', '' );
		$email_confirmation = get_user_meta( $user_id, 'pmpro_email_confirmation_key', true );

		if ( in_array( $email_confirmation, $status ) ) {
			$r = true;
		} else {
			$r = false;
		}

		$r = apply_filters( 'pmpro_approvals_email_confirmation_status', $r );

		return $r;
	}


	/**
	 * Integrate with Membership Directory Add On.
	 * @since 1.3
	 */
	public static function pmpro_member_directory_sql_parts( $sql_parts, $levels, $s, $pn, $limit, $start, $end, $order_by, $order ) {
		$level_ids = empty( $levels ) ? array() : array_map( 'intval', explode( ',', $levels ) );
		if ( ! self::directory_needs_approval_check( $level_ids ) ) {
			return $sql_parts;
		}

		global $wpdb;
		$sql_parts['JOIN'] .= "LEFT JOIN {$wpdb->usermeta} umm
		ON umm.meta_key = CONCAT('pmpro_approval_', mu.membership_id)
		  AND umm.meta_key != 'pmpro_approval_log'
		  AND u.ID = umm.user_id ";

		$sql_parts['WHERE'] .= "AND ( umm.meta_value LIKE '%approved%' OR umm.meta_value IS NULL ) ";

		return $sql_parts;
	}

		/**
	 * Helper function to change the order status to 'success' for Pay By Check Add On when user is approved.
	 * @since 1.4
	 */
	public static function pmpro_pay_by_check_approve( $user_id, $level_id, $order_id = NULL ) {

		//If Pay By Check Add On not set, just bail.
		if ( ! defined( 'PMPROPBC_VER' ) ) {
			return;
		}

		// User's have to physically set this as a filter for now.
		if ( ! apply_filters( 'pmpro_approvals_pbc_success_on_approval', false ) ) {
			return;
		}

		//Check to see if the user's level that was approved had pay by check.
		$requires_check = pmpropbc_getOptions( $level_id );

		if ( $requires_check ) {
			$order = new MemberOrder();
			$order->getLastMemberOrder( $user_id, 'pending', $level_id );

			if ( isset( $order->gateway ) && $order->gateway == 'check' ) {
				$order->status = 'success';
				$order->saveOrder();
			}
		}
	}

	/**
	 * Get level ID's that require approval.
	 * 
	 * @return array $level_ids An array of level_ids that requires approval.
	 * @since 1.5
	 */
	public static function get_all_approval_level_ids() {
		$all_levels = pmpro_getAllLevels( true, true );
		
		$approval_levels = array();
		foreach( $all_levels as $level_id => $data) {
			if ( self::requiresApproval( $level_id ) ) {
				$approval_levels[] = $level_id;
			}
			
		}

		return $approval_levels;

	}


	/**
	 * Add a link to the plugin action links.
	 *
	 * @since TBD
	 *
	 * @param array $links The existing plugin action links.
	 * @return array The updated plugin action links.
	 */
	public static function plugin_action_links( $links ) {
		if ( defined( 'PMPRO_VERSION' ) && current_user_can( 'pmpro_approvals' ) ) {
			$new_links = array(
				'<a href="' . esc_url( admin_url( 'admin.php?page=pmpro-approvals&status=pending' ) ) . '">' . esc_html__( 'View Pending Approvals', 'pmpro-approvals' ) . '</a>',
			);
			$links = array_merge( $new_links, $links );
		}
		return $links;
	}

	/**
	 * Add links to the plugin row meta
	 */
	public static function plugin_row_meta( $links, $file ) {
		if ( strpos( $file, 'pmpro-approvals' ) !== false ) {
			$new_links = array(
				'<a href="' . esc_url( 'https://www.paidmembershipspro.com/add-ons/approval-process-membership/' ) . '" title="' . esc_attr( __( 'View Documentation', 'pmpro-approvals' ) ) . '">' . __( 'Docs', 'pmpro-approvals' ) . '</a>',
				'<a href="' . esc_url( 'https://paidmembershipspro.com/support/' ) . '" title="' . esc_attr( __( 'Visit Customer Support Forum', 'pmpro-approvals' ) ) . '">' . __( 'Support', 'pmpro-approvals' ) . '</a>',
			);
			$links     = array_merge( $links, $new_links );
		}
		return $links;
	}

	/**
	 * Load the languages folder for i18n.
	 * Translations can be found within 'languages' folder.
	 * @since 1.0.5
	 */
	public static function text_domain() {

		load_plugin_textdomain( 'pmpro-approvals', false, basename( dirname( __FILE__ ) ) . '/languages' );
	}

} // end class

PMPro_Approvals::get_instance();
