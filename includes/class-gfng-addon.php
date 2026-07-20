<?php
/**
 * Gravity Forms Add-On Framework integration: settings, per-form tab, admin
 * pages, and subsystem bootstrapping.
 *
 * @package GF_Notification_Guard
 */

defined( 'ABSPATH' ) || exit;

GFForms::include_addon_framework();

/**
 * The plugin's GFAddOn. Owns global/per-form settings and the admin UI, and
 * wires up the capture, retry, alert and report subsystems.
 */
class GFNG_Addon extends GFAddOn {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	protected $_version = GFNG_VERSION;

	/**
	 * Minimum Gravity Forms version.
	 *
	 * @var string
	 */
	protected $_min_gravityforms_version = GFNG_MIN_GF_VERSION;

	/**
	 * Add-on slug / text domain.
	 *
	 * @var string
	 */
	protected $_slug = 'gf-notification-guard';

	/**
	 * Plugin basename path.
	 *
	 * @var string
	 */
	protected $_path = GFNG_PLUGIN_BASENAME;

	/**
	 * Full plugin file path.
	 *
	 * @var string
	 */
	protected $_full_path = GFNG_PLUGIN_FILE;

	/**
	 * Plugin title.
	 *
	 * @var string
	 */
	protected $_title = 'Gravity Forms Notification Guard';

	/**
	 * Short title used in menus.
	 *
	 * @var string
	 */
	protected $_short_title = 'Notification Guard';

	/**
	 * Capabilities required for the add-on's areas.
	 *
	 * @var array
	 */
	protected $_capabilities = array( 'gravityforms_edit_forms' );

	/**
	 * Capability for the settings page.
	 *
	 * @var string
	 */
	protected $_capabilities_settings_page = 'gravityforms_edit_forms';

	/**
	 * Capability for the per-form settings tab.
	 *
	 * @var string
	 */
	protected $_capabilities_form_settings = 'gravityforms_edit_forms';

	/**
	 * Capability required to uninstall.
	 *
	 * @var string
	 */
	protected $_capabilities_uninstall = 'gravityforms_uninstall';

	/**
	 * Singleton instance.
	 *
	 * @var GFNG_Addon|null
	 */
	private static $_instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return GFNG_Addon
	 */
	public static function get_instance() {
		if ( null === self::$_instance ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	/**
	 * Boot subsystems on every request (front end submissions + cron included).
	 *
	 * @return void
	 */
	public function init() {
		parent::init();

		GFNG_Capture::init();
		GFNG_Retry::init();
		GFNG_Alerts::init();
		GFNG_Report::init();
	}

	/**
	 * Admin-only wiring: menu, assets, and the Resend action handler.
	 *
	 * @return void
	 */
	public function init_admin() {
		parent::init_admin();

		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_init', array( $this, 'handle_resend' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'maybe_enqueue_admin_css' ) );
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------- */

	/**
	 * Global settings fields (Forms → Settings → Notification Guard).
	 *
	 * @return array
	 */
	public function plugin_settings_fields() {
		return array(
			array(
				'title'       => esc_html__( 'Independent Alerts', 'gf-notification-guard' ),
				'description' => esc_html__( 'Alerts travel on a channel separate from the mail system that may be failing. Configure at least one.', 'gf-notification-guard' ),
				'fields'      => array(
					array(
						'name'    => 'enable_alerts',
						'label'   => esc_html__( 'Enable alerts', 'gf-notification-guard' ),
						'type'    => 'checkbox',
						'choices' => array(
							array(
								'name'          => 'enable_alerts',
								'label'         => esc_html__( 'Send an alert when a notification fails or is silently skipped', 'gf-notification-guard' ),
								'default_value' => 1,
							),
						),
					),
					array(
						'name'        => 'alert_email',
						'label'       => esc_html__( 'Secondary alert email', 'gf-notification-guard' ),
						'type'        => 'text',
						'class'       => 'medium',
						'description' => esc_html__( 'Use an address on a different mail system from your form notifications.', 'gf-notification-guard' ),
					),
					array(
						'name'                => 'alert_webhook',
						'label'               => esc_html__( 'Webhook URL (Slack-compatible)', 'gf-notification-guard' ),
						'type'                => 'text',
						'class'               => 'medium',
						'validation_callback' => array( $this, 'validate_webhook' ),
						'description'         => esc_html__( 'A JSON POST is sent here. Paste a Slack (or compatible) incoming webhook URL.', 'gf-notification-guard' ),
					),
					array(
						'name'    => 'alert_webhook_detail',
						'label'   => esc_html__( 'Webhook detail', 'gf-notification-guard' ),
						'type'    => 'checkbox',
						'choices' => array(
							array(
								'name'          => 'alert_webhook_detail',
								'label'         => esc_html__( 'Include notification names in the webhook payload (off = entry IDs and form title only)', 'gf-notification-guard' ),
								'default_value' => 0,
							),
						),
					),
				),
			),
			array(
				'title'  => esc_html__( 'Auto-Retry', 'gf-notification-guard' ),
				'fields' => array(
					array(
						'name'    => 'enable_retries',
						'label'   => esc_html__( 'Automatic retries', 'gf-notification-guard' ),
						'type'    => 'checkbox',
						'choices' => array(
							array(
								'name'          => 'enable_retries',
								'label'         => esc_html__( 'Retry failed sends automatically (3 attempts, 5 / 30 / 120 minute backoff)', 'gf-notification-guard' ),
								'default_value' => 1,
							),
						),
					),
				),
			),
			array(
				'title'  => esc_html__( 'Weekly Report', 'gf-notification-guard' ),
				'fields' => array(
					array(
						'name'    => 'enable_report',
						'label'   => esc_html__( 'Weekly Lead Delivery Report', 'gf-notification-guard' ),
						'type'    => 'checkbox',
						'choices' => array(
							array(
								'name'          => 'enable_report',
								'label'         => esc_html__( 'Email a per-form delivery summary every Monday', 'gf-notification-guard' ),
								'default_value' => 1,
							),
						),
					),
					array(
						'name'        => 'report_email',
						'label'       => esc_html__( 'Report recipient', 'gf-notification-guard' ),
						'type'        => 'text',
						'class'       => 'medium',
						'description' => esc_html__( 'Leave blank to send to the site admin email.', 'gf-notification-guard' ),
					),
				),
			),
			array(
				'title'  => esc_html__( 'License & White-Label', 'gf-notification-guard' ),
				'fields' => array(
					array(
						'name'          => 'license_tier',
						'label'         => esc_html__( 'License tier', 'gf-notification-guard' ),
						'type'          => 'select',
						'default_value' => 'single',
						'choices'       => array(
							array(
								'label' => esc_html__( 'Single Site', 'gf-notification-guard' ),
								'value' => 'single',
							),
							array(
								'label' => esc_html__( 'Agency (white-label report)', 'gf-notification-guard' ),
								'value' => 'agency',
							),
						),
					),
					array(
						'name'        => 'report_logo',
						'label'       => esc_html__( 'Report logo URL (Agency)', 'gf-notification-guard' ),
						'type'        => 'text',
						'class'       => 'medium',
						'description' => esc_html__( 'Shown at the top of the weekly report on the Agency tier.', 'gf-notification-guard' ),
					),
					array(
						'name'  => 'report_footer',
						'label' => esc_html__( 'Report footer (Agency)', 'gf-notification-guard' ),
						'type'  => 'textarea',
						'class' => 'medium',
					),
				),
			),
			array(
				'title'  => esc_html__( 'Data Retention', 'gf-notification-guard' ),
				'fields' => array(
					array(
						'name'          => 'retention_days',
						'label'         => esc_html__( 'Keep ledger history for (days)', 'gf-notification-guard' ),
						'type'          => 'text',
						'class'         => 'small',
						'default_value' => 90,
						'description'   => esc_html__( 'Older rows are pruned automatically each day.', 'gf-notification-guard' ),
					),
				),
			),
		);
	}

	/**
	 * Per-form settings tab fields.
	 *
	 * @param array $form The form.
	 * @return array
	 */
	public function form_settings_fields( $form ) {
		return array(
			array(
				'title'  => esc_html__( 'Notification Guard', 'gf-notification-guard' ),
				'fields' => array(
					array(
						'name'    => 'gfng_enabled',
						'label'   => esc_html__( 'Monitoring', 'gf-notification-guard' ),
						'type'    => 'checkbox',
						'choices' => array(
							array(
								'name'          => 'gfng_enabled',
								'label'         => esc_html__( 'Monitor this form for notification failures', 'gf-notification-guard' ),
								'default_value' => 1,
							),
						),
					),
					array(
						'name'        => 'gfng_form_alert_email',
						'label'       => esc_html__( 'Form-specific alert email', 'gf-notification-guard' ),
						'type'        => 'text',
						'class'       => 'medium',
						'description' => esc_html__( 'Optional. Overrides the global alert email for this form only.', 'gf-notification-guard' ),
					),
				),
			),
		);
	}

	/**
	 * Validate the webhook URL field.
	 *
	 * @param array  $field The field.
	 * @param string $value Submitted value.
	 * @return void
	 */
	public function validate_webhook( $field, $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return;
		}

		if ( ! wp_http_validate_url( $value ) || 0 !== strpos( $value, 'https://' ) ) {
			$this->set_field_error( $field, esc_html__( 'Enter a valid https:// webhook URL.', 'gf-notification-guard' ) );
		}
	}

	/**
	 * Reschedule the report whenever settings are saved.
	 *
	 * @param array $settings The saved settings.
	 * @return void
	 */
	public function update_plugin_settings( $settings ) {
		parent::update_plugin_settings( $settings );
		GFNG_Report::maybe_schedule();
	}

	/* ---------------------------------------------------------------------
	 * Admin menu & pages
	 * ------------------------------------------------------------------- */

	/**
	 * Resolve the capability to gate our admin pages on.
	 *
	 * Gravity Forms grants its granular capabilities (e.g.
	 * `gravityforms_edit_forms`) through a `user_has_cap` filter, but does not
	 * add them to the administrator role. An administrator therefore fails a
	 * literal `current_user_can( 'gravityforms_edit_forms' )` check and instead
	 * holds `gform_full_access`. Mirror how core Gravity Forms builds its own
	 * menu: use the first granular cap the user actually has, falling back to
	 * `gform_full_access` so administrators aren't locked out.
	 *
	 * @return string
	 */
	private function menu_capability() {
		$cap = GFCommon::current_user_can_which( array( 'gravityforms_edit_forms' ) );

		return $cap ? $cap : 'gform_full_access';
	}

	/**
	 * Add the "Notification Guard" submenu under the Forms top-level menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$capability = $this->menu_capability();

		add_submenu_page(
			'gf_edit_forms',
			esc_html__( 'Notification Guard', 'gf-notification-guard' ),
			esc_html__( 'Notification Guard', 'gf-notification-guard' ),
			$capability,
			'gfng_dashboard',
			array( $this, 'render_admin_page' )
		);

		// Second slug so the Ledger tab has its own page for row actions.
		add_submenu_page(
			'',
			esc_html__( 'Notification Ledger', 'gf-notification-guard' ),
			esc_html__( 'Notification Ledger', 'gf-notification-guard' ),
			$capability,
			'gfng_ledger',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Render the tabbed admin page (Dashboard / Ledger / Settings).
	 *
	 * @return void
	 */
	public function render_admin_page() {
		if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'gf-notification-guard' ) );
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'gfng_dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = ( 'gfng_ledger' === $page ) ? 'ledger' : 'dashboard';

		$dashboard_url = admin_url( 'admin.php?page=gfng_dashboard' );
		$ledger_url    = admin_url( 'admin.php?page=gfng_ledger' );
		$settings_url  = admin_url( 'admin.php?page=gf_settings&subview=' . $this->_slug );

		echo '<div class="wrap gfng-wrap">';
		echo '<h1>' . esc_html__( 'Notification Guard', 'gf-notification-guard' ) . '</h1>';

		echo '<nav class="nav-tab-wrapper">';
		printf(
			'<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
			esc_url( $dashboard_url ),
			'dashboard' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Dashboard', 'gf-notification-guard' )
		);
		printf(
			'<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
			esc_url( $ledger_url ),
			'ledger' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Ledger', 'gf-notification-guard' )
		);
		printf(
			'<a href="%1$s" class="nav-tab">%2$s</a>',
			esc_url( $settings_url ),
			esc_html__( 'Settings', 'gf-notification-guard' )
		);
		echo '</nav>';

		$this->render_admin_notices();

		if ( 'ledger' === $tab ) {
			$this->render_ledger_tab();
		} else {
			$this->render_dashboard_tab();
		}

		echo '</div>';
	}

	/**
	 * Dashboard tab: per-form health cards for the last 7 days.
	 *
	 * @return void
	 */
	private function render_dashboard_tab() {
		$stats = GFNG_Ledger::stats_by_form( 7 );
		$forms = class_exists( 'GFAPI' ) ? GFAPI::get_forms() : array();

		echo '<p class="description" style="margin:16px 0;">' . esc_html__( 'Delivery health over the last 7 days.', 'gf-notification-guard' ) . '</p>';

		if ( empty( $forms ) ) {
			echo '<div class="gfng-empty"><p>' . esc_html__( 'No Gravity Forms found yet. Create a form with a notification to begin monitoring.', 'gf-notification-guard' ) . '</p></div>';
			return;
		}

		echo '<div class="gfng-cards">';
		foreach ( $forms as $form ) {
			$fid  = (int) $form['id'];
			$row  = $stats[ $fid ] ?? array(
				'sent'     => 0,
				'failed'   => 0,
				'skipped'  => 0,
				'retrying' => 0,
				'total'    => 0,
			);
			$this->render_health_card( $form, $row );
		}
		echo '</div>';
	}

	/**
	 * Render a single per-form health card.
	 *
	 * @param array $form Form.
	 * @param array $row  Aggregated stats for this form.
	 * @return void
	 */
	private function render_health_card( $form, $row ) {
		$attempted = (int) $row['sent'] + (int) $row['failed'];
		$rate      = $attempted > 0 ? (int) round( ( $row['sent'] / $attempted ) * 100 ) : 100;

		if ( $row['failed'] > 0 ) {
			$badge = 'red';
			$label = __( 'Failures', 'gf-notification-guard' );
		} elseif ( $row['skipped'] > 0 ) {
			$badge = 'amber';
			$label = __( 'Skips', 'gf-notification-guard' );
		} else {
			$badge = 'green';
			$label = __( 'Healthy', 'gf-notification-guard' );
		}

		$ledger_url = add_query_arg(
			array(
				'page'    => 'gfng_ledger',
				'form_id' => (int) $form['id'],
			),
			admin_url( 'admin.php' )
		);

		echo '<div class="gfng-card gfng-card-' . esc_attr( $badge ) . '">';
		echo '<div class="gfng-card-head">';
		echo '<h3>' . esc_html( $form['title'] ) . '</h3>';
		echo '<span class="gfng-dot gfng-dot-' . esc_attr( $badge ) . '" title="' . esc_attr( $label ) . '"></span>';
		echo '</div>';

		echo '<div class="gfng-rate">' . esc_html( $rate . '%' ) . ' <span>' . esc_html__( 'delivery rate', 'gf-notification-guard' ) . '</span></div>';

		echo '<ul class="gfng-metrics">';
		printf( '<li><strong style="color:#10B981;">%d</strong> %s</li>', (int) $row['sent'], esc_html__( 'sent', 'gf-notification-guard' ) );
		printf( '<li><strong style="color:#EF4444;">%d</strong> %s</li>', (int) $row['failed'], esc_html__( 'failed', 'gf-notification-guard' ) );
		printf( '<li><strong style="color:#F59E0B;">%d</strong> %s</li>', (int) $row['skipped'], esc_html__( 'skipped', 'gf-notification-guard' ) );
		echo '</ul>';

		printf(
			'<a class="gfng-card-link" href="%1$s">%2$s &rarr;</a>',
			esc_url( $ledger_url ),
			esc_html__( 'View ledger', 'gf-notification-guard' )
		);
		echo '</div>';
	}

	/**
	 * Ledger tab: the filterable WP_List_Table.
	 *
	 * @return void
	 */
	private function render_ledger_tab() {
		require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-ledger-table.php';

		$table = new GFNG_Ledger_Table();
		$table->prepare_items();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="gfng_ledger" />';
		$table->search_box( esc_html__( 'Search recipients', 'gf-notification-guard' ), 'gfng-search' );
		$table->display();
		echo '</form>';
	}

	/**
	 * Handle the Resend row action.
	 *
	 * @return void
	 */
	public function handle_resend() {
		if ( ! isset( $_GET['action'], $_GET['row'] ) || 'gfng_resend' !== $_GET['action'] ) {
			return;
		}

		$row_id = absint( wp_unslash( $_GET['row'] ) );

		if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to resend notifications.', 'gf-notification-guard' ) );
		}

		check_admin_referer( 'gfng_resend_' . $row_id );

		$result = GFNG_Retry::manual_resend( $row_id );
		$status = is_wp_error( $result ) ? 'error' : 'success';

		$redirect = add_query_arg(
			array(
				'page'         => 'gfng_ledger',
				'gfng_notice'  => $status,
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render admin notices from the Resend redirect.
	 *
	 * @return void
	 */
	private function render_admin_notices() {
		$notice = isset( $_GET['gfng_notice'] ) ? sanitize_key( wp_unslash( $_GET['gfng_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $notice ) {
			return;
		}

		if ( 'success' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Notification resent.', 'gf-notification-guard' ) . '</p></div>';
		} else {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The notification could not be resent. Check the ledger reason for details.', 'gf-notification-guard' ) . '</p></div>';
		}
	}

	/* ---------------------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueue the admin stylesheet only on our pages.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function maybe_enqueue_admin_css( $hook ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $page, array( 'gfng_dashboard', 'gfng_ledger' ), true ) ) {
			return;
		}

		wp_register_style( 'gfng-admin', false, array(), GFNG_VERSION );
		wp_enqueue_style( 'gfng-admin' );
		wp_add_inline_style( 'gfng-admin', $this->admin_css() );
	}

	/**
	 * Inline admin CSS. Kept here to avoid shipping a separate asset for a
	 * small, WP-native styled surface.
	 *
	 * @return string
	 */
	private function admin_css() {
		return '
		.gfng-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px;margin-top:16px;}
		.gfng-card{background:#fff;border:1px solid #E2E8F0;border-left-width:4px;border-radius:8px;padding:16px;box-shadow:0 1px 2px rgba(15,23,42,.04);}
		.gfng-card-green{border-left-color:#10B981;}
		.gfng-card-amber{border-left-color:#F59E0B;}
		.gfng-card-red{border-left-color:#EF4444;}
		.gfng-card-head{display:flex;align-items:center;justify-content:space-between;gap:8px;}
		.gfng-card-head h3{margin:0;font-size:15px;color:#0F172A;}
		.gfng-dot{width:12px;height:12px;border-radius:50%;display:inline-block;flex:0 0 auto;}
		.gfng-dot-green{background:#10B981;}
		.gfng-dot-amber{background:#F59E0B;}
		.gfng-dot-red{background:#EF4444;}
		.gfng-rate{font-size:28px;font-weight:700;color:#0F172A;margin:10px 0 2px;}
		.gfng-rate span{font-size:12px;font-weight:400;color:#64748B;}
		.gfng-metrics{list-style:none;margin:8px 0 12px;padding:0;display:flex;gap:16px;}
		.gfng-metrics li{font-size:13px;color:#64748B;}
		.gfng-card-link{font-size:13px;text-decoration:none;}
		.gfng-empty{background:#F8FAFC;border:1px dashed #CBD5E1;border-radius:8px;padding:24px;text-align:center;color:#64748B;margin-top:16px;}
		.gfng-badge{display:inline-block;padding:2px 8px;border-radius:10px;color:#fff;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.02em;}
		';
	}
}
