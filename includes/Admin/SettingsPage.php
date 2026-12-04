<?php

namespace SentryPrime\Fixes\Admin;

use SentryPrime\Fixes\Support\Logger;
use SentryPrime\Fixes\Support\RequestAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SettingsPage {

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function enqueue_assets() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( $page === '' || strpos( $page, 'sentryprime' ) !== 0 ) {
			return;
		}
		wp_enqueue_script(
			'sentryprime-admin-settings',
			SENTRYPRIME_PLUGIN_URL . 'assets/admin-settings.js',
			array(),
			SENTRYPRIME_VERSION,
			true
		);
	}

	public function menu() {
		add_menu_page(
			'SentryPrime Accessibility Fixes',
			'SentryPrime',
			'manage_options',
			'sentryprime',
			array( $this, 'render' ),
			'dashicons-universal-access-alt',
			82
		);
		add_submenu_page(
			'sentryprime',
			'API Settings',
			'API Settings',
			'manage_options',
			'sentryprime',
			array( $this, 'render' )
		);
		add_submenu_page(
			'sentryprime',
			'Request Logs',
			'Request Logs',
			'manage_options',
			'sentryprime-logs',
			array( $this, 'render_logs' )
		);
	}

	public function handle_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( empty( $_POST['afe_action'] ) || empty( $_POST['_wpnonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sentryprime_settings' ) ) {
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_POST['afe_action'] ) );

		if ( $action === 'set_logging' ) {
			$enabled = ! empty( $_POST['sentryprime_logging'] ) ? '1' : '0';
			update_option( 'sentryprime_logging', $enabled, false );
			add_settings_error( 'sentryprime', 'sentryprime_logging', $enabled === '1' ? 'Request logging is on.' : 'Request logging is off.', 'updated' );
			return;
		}

		$keys = \SentryPrime\Fixes\Support\Options::get( 'sentryprime_api_keys', 'afe_api_keys', array() );
		if ( ! is_array( $keys ) ) {
			$keys = array();
		}

		if ( $action === 'create_key' ) {
			$label  = isset( $_POST['afe_label'] ) ? sanitize_text_field( wp_unslash( $_POST['afe_label'] ) ) : 'SentryPrime';
			$keys[] = array(
				'label'      => $label,
				'key'        => wp_generate_password( 40, false, false ),
				'created_at' => current_time( 'mysql' ),
			);
			\SentryPrime\Fixes\Support\Options::update( 'sentryprime_api_keys', $keys );
			add_settings_error( 'sentryprime', 'afe_key_created', 'API key created.', 'updated' );
		}

		if ( $action === 'delete_key' && isset( $_POST['afe_key_index'] ) ) {
			$i = (int) $_POST['afe_key_index'];
			if ( isset( $keys[ $i ] ) ) {
				unset( $keys[ $i ] );
				\SentryPrime\Fixes\Support\Options::update( 'sentryprime_api_keys', array_values( $keys ) );
				add_settings_error( 'sentryprime', 'afe_key_deleted', 'API key deleted.', 'updated' );
			}
		}

		if ( $action === 'delete_log' && isset( $_POST['afe_log_file'] ) ) {
			$file = sanitize_file_name( wp_unslash( $_POST['afe_log_file'] ) );
			if ( Logger::delete_file( $file ) ) {
				add_settings_error( 'sentryprime', 'afe_log_deleted', 'Log file deleted.', 'updated' );
			} else {
				add_settings_error( 'sentryprime', 'afe_log_delete_failed', 'Could not delete log file.', 'error' );
			}
		}

		if ( $action === 'delete_audit' && isset( $_POST['afe_request_id'] ) ) {
			RequestAudit::delete( sanitize_text_field( wp_unslash( $_POST['afe_request_id'] ) ) );
			add_settings_error( 'sentryprime', 'afe_audit_deleted', 'Request log deleted.', 'updated' );
		}

		if ( $action === 'clear_audits' ) {
			RequestAudit::clear_all();
			add_settings_error( 'sentryprime', 'afe_audits_cleared', 'All request audits cleared.', 'updated' );
		}
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$keys = \SentryPrime\Fixes\Support\Options::get( 'sentryprime_api_keys', 'afe_api_keys', array() );
		if ( ! is_array( $keys ) ) {
			$keys = array();
		}
		$base = rest_url( SENTRYPRIME_REST_NAMESPACE );
		settings_errors( 'sentryprime' );
		?>
		<div class="wrap">
			<h1>SentryPrime — API Settings</h1>
			<div class="notice notice-warning"><p>
				<strong>Do not activate this alongside the previous SentryPrime scanner plugin.</strong>
				Deactivate that plugin first. SentryPrime keeps using the same URLs under
				<code><?php echo esc_html( SENTRYPRIME_REST_NAMESPACE ); ?></code>.
			</p></div>

			<h2>REST base URL (SentryPrime)</h2>
			<p>
				<code id="afe-rest-base"><?php echo esc_html( $base ); ?></code>
				<button type="button" class="button button-small" data-afe-copy-target="afe-rest-base">Copy</button>
			</p>
			<p>Auth header: <code>Authorization: Bearer {api_key}</code></p>

			<h2>API keys</h2>
			<table class="widefat striped">
				<thead>
					<tr><th>Label</th><th>Key</th><th>Created</th><th></th></tr>
				</thead>
				<tbody>
				<?php if ( empty( $keys ) ) : ?>
					<tr><td colspan="4">No keys yet. Create one for SentryPrime.</td></tr>
				<?php else : ?>
					<?php foreach ( $keys as $i => $row ) : ?>
						<tr>
							<td><?php echo esc_html( isset( $row['label'] ) ? $row['label'] : '' ); ?></td>
							<td><code><?php echo esc_html( isset( $row['key'] ) ? $row['key'] : '' ); ?></code></td>
							<td><?php echo esc_html( isset( $row['created_at'] ) ? $row['created_at'] : '' ); ?></td>
							<td>
								<form method="post" style="display:inline">
									<?php wp_nonce_field( 'sentryprime_settings' ); ?>
									<input type="hidden" name="afe_action" value="delete_key" />
									<input type="hidden" name="afe_key_index" value="<?php echo (int) $i; ?>" />
									<button class="button-link-delete">Revoke</button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>

			<form method="post" style="margin-top:1em">
				<?php wp_nonce_field( 'sentryprime_settings' ); ?>
				<input type="hidden" name="afe_action" value="create_key" />
				<label>Label <input type="text" name="afe_label" value="SentryPrime" /></label>
				<?php submit_button( 'Generate API key', 'primary', 'submit', false ); ?>
			</form>

			<h2>Endpoints (same as legacy plugin)</h2>
			<ul>
				<li><code>GET <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/test-connection' ) ); ?></code></li>
				<li><code>GET <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/pages' ) ); ?></code> (public)</li>
				<li><code>GET <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/resolve-page' ) ); ?></code></li>
				<li><code>GET <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/site-info' ) ); ?></code></li>
				<li><code>POST <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/apply-fixes' ) ); ?></code></li>
				<li><code>POST <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/rollback-fixes' ) ); ?></code></li>
				<li><code>GET <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/applied-fixes/{page_id}' ) ); ?></code></li>
				<li><code>POST <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/register-violations' ) ); ?></code></li>
				<li><code>GET <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/violations' ) ); ?></code></li>
				<li><code>POST <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/scan' ) ); ?></code> (ack stub)</li>
				<li><code>GET <?php echo esc_html( rest_url( SENTRYPRIME_REST_NAMESPACE . '/scan-history' ) ); ?></code> (ack stub)</li>
			</ul>
			<p class="description">Also registered: <code><?php echo esc_html( SENTRYPRIME_REST_NAMESPACE_CURRENT ); ?></code>.</p>
		</div>
		<?php
	}

	public function render_logs() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$detail_id = isset( $_GET['afe_request'] ) ? sanitize_text_field( wp_unslash( $_GET['afe_request'] ) ) : '';
		$tab       = isset( $_GET['afe_tab'] ) ? sanitize_text_field( wp_unslash( $_GET['afe_tab'] ) ) : 'requests';

		settings_errors( 'sentryprime' );
		$logging_on = Logger::enabled();
		?>
		<div class="wrap">
			<h1>SentryPrime — Request Logs</h1>
			<form method="post" style="margin:1em 0">
				<?php wp_nonce_field( 'sentryprime_settings' ); ?>
				<input type="hidden" name="afe_action" value="set_logging" />
				<label>
					<input type="checkbox" name="sentryprime_logging" value="1" <?php checked( $logging_on ); ?> />
					Record request logs
				</label>
				<?php submit_button( 'Save', 'secondary', 'submit', false ); ?>
			</form>
			<p>Logging is off until you turn it on. Logs are stored in the uploads directory, not in the plugin folder.</p>
			<p>
				<a class="nav-tab <?php echo esc_attr( $tab === 'requests' ? 'nav-tab-active' : '' ); ?>"
					href="<?php echo esc_url( admin_url( 'admin.php?page=sentryprime-logs&afe_tab=requests' ) ); ?>">API requests</a>
				<a class="nav-tab <?php echo esc_attr( $tab === 'files' ? 'nav-tab-active' : '' ); ?>"
					href="<?php echo esc_url( admin_url( 'admin.php?page=sentryprime-logs&afe_tab=files' ) ); ?>">Raw files</a>
			</p>

			<?php if ( $tab === 'files' ) : ?>
				<?php $this->render_file_logs(); ?>
			<?php elseif ( $detail_id !== '' ) : ?>
				<?php $this->render_request_detail( $detail_id ); ?>
			<?php else : ?>
				<?php $this->render_request_list(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_request_list() {
		$entries = RequestAudit::list_entries( 80 );
		?>
		<form method="post" style="margin-bottom:1em" data-afe-confirm="Clear all request audits?">
			<?php wp_nonce_field( 'sentryprime_settings' ); ?>
			<input type="hidden" name="afe_action" value="clear_audits" />
			<button type="submit" class="button">Clear all request audits</button>
		</form>

		<?php if ( empty( $entries ) ) : ?>
			<p>No API requests logged yet. They appear after SentryPrime calls apply-fixes / rollback / etc.</p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th>Time</th>
					<th>Endpoint</th>
					<th>Page</th>
					<th>Result</th>
					<th>Fixes</th>
					<th></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $entries as $entry ) : ?>
				<?php
				$sum = isset( $entry['summary'] ) && is_array( $entry['summary'] ) ? $entry['summary'] : array();
				$ok  = ! empty( $entry['success'] );
				?>
				<tr>
					<td><?php echo esc_html( isset( $entry['timestamp'] ) ? $entry['timestamp'] : '' ); ?></td>
					<td><code><?php echo esc_html( isset( $entry['endpoint'] ) ? $entry['endpoint'] : '' ); ?></code></td>
					<td>
						<?php
						echo esc_html( isset( $entry['page_url'] ) ? $entry['page_url'] : '' );
						if ( ! empty( $entry['page_id'] ) ) {
							echo ' <span class="description">(#' . (int) $entry['page_id'] . ')</span>';
						}
						?>
					</td>
					<td>
						<?php if ( $ok ) : ?>
							<span style="color:green">OK</span>
						<?php else : ?>
							<span style="color:#b32d2e">FAIL</span>
							<?php if ( ! empty( $entry['error'] ) ) : ?>
								<br><span class="description"><?php echo esc_html( $entry['error'] ); ?></span>
							<?php endif; ?>
						<?php endif; ?>
					</td>
					<td>
						<?php
						echo esc_html(
							sprintf(
								'total %d · applied %d · partial %d · failed %d · noop %d',
								isset( $sum['total'] ) ? (int) $sum['total'] : 0,
								isset( $sum['applied'] ) ? (int) $sum['applied'] : 0,
								isset( $sum['partial'] ) ? (int) $sum['partial'] : 0,
								isset( $sum['failed'] ) ? (int) $sum['failed'] : 0,
								isset( $sum['noop'] ) ? (int) $sum['noop'] : 0
							)
						);
						?>
					</td>
					<td>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=sentryprime-logs&afe_tab=requests&afe_request=' . rawurlencode( $entry['request_id'] ) ) ); ?>">
							View
						</a>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * @param string $request_id
	 */
	private function render_request_detail( $request_id ) {
		$entry = RequestAudit::get( $request_id );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=sentryprime-logs&afe_tab=requests' ) ) . '">&larr; Back to list</a></p>';
		if ( ! is_array( $entry ) ) {
			echo '<p>Request not found.</p>';
			return;
		}
		?>
		<form method="post" style="margin-bottom:1em" data-afe-confirm="Delete this request log?">
			<?php wp_nonce_field( 'sentryprime_settings' ); ?>
			<input type="hidden" name="afe_action" value="delete_audit" />
			<input type="hidden" name="afe_request_id" value="<?php echo esc_attr( $request_id ); ?>" />
			<button type="submit" class="button">Delete this request</button>
		</form>

		<h2>Summary</h2>
		<table class="widefat striped" style="max-width:900px">
			<tr><th>Request ID</th><td><code><?php echo esc_html( $entry['request_id'] ); ?></code></td></tr>
			<tr><th>Time</th><td><?php echo esc_html( isset( $entry['timestamp'] ) ? $entry['timestamp'] : '' ); ?></td></tr>
			<tr><th>Endpoint</th><td><code><?php echo esc_html( isset( $entry['endpoint'] ) ? $entry['endpoint'] : '' ); ?></code></td></tr>
			<tr><th>Page URL</th><td><?php echo esc_html( isset( $entry['page_url'] ) ? $entry['page_url'] : '' ); ?></td></tr>
			<tr><th>Page ID</th><td><?php echo isset( $entry['page_id'] ) ? (int) $entry['page_id'] : 0; ?></td></tr>
			<tr><th>Success</th><td><?php echo ! empty( $entry['success'] ) ? 'yes' : 'no'; ?></td></tr>
			<?php if ( ! empty( $entry['error'] ) ) : ?>
				<tr><th>Error</th><td><?php echo esc_html( $entry['error'] ); ?></td></tr>
			<?php endif; ?>
		</table>

		<h2>Inbound payload</h2>
		<textarea readonly rows="14" style="width:100%;font-family:Consolas,Monaco,monospace;font-size:12px;"><?php
			echo esc_textarea( wp_json_encode( isset( $entry['payload'] ) ? $entry['payload'] : array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		?></textarea>

		<h2>Per-fix results</h2>
		<?php
		$fixes = isset( $entry['fixes'] ) && is_array( $entry['fixes'] ) ? $entry['fixes'] : array();
		if ( empty( $fixes ) ) {
			echo '<p>No per-fix rows (endpoint may not apply fixes).</p>';
		} else {
			?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th>#</th>
						<th>Violation</th>
						<th>Target</th>
						<th>Status</th>
						<th>Reason</th>
						<th>Ops</th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $fixes as $fix ) : ?>
					<tr>
						<td><?php echo isset( $fix['fix_num'] ) ? (int) $fix['fix_num'] : ''; ?></td>
						<td>
							<code><?php echo esc_html( isset( $fix['violationId'] ) ? $fix['violationId'] : '' ); ?></code>
							<?php if ( ! empty( $fix['compound_from'] ) ) : ?>
								<br><span class="description">from <?php echo esc_html( $fix['compound_from'] ); ?></span>
							<?php endif; ?>
						</td>
						<td style="max-width:220px;word-break:break-all"><?php echo esc_html( isset( $fix['target'] ) ? $fix['target'] : '' ); ?></td>
						<td><strong><?php echo esc_html( isset( $fix['status'] ) ? $fix['status'] : '' ); ?></strong></td>
						<td><?php echo esc_html( isset( $fix['reason'] ) ? $fix['reason'] : '' ); ?></td>
						<td>
							<?php
							if ( ! empty( $fix['ops'] ) && is_array( $fix['ops'] ) ) {
								foreach ( $fix['ops'] as $op ) {
									echo '<div><code>' . esc_html( isset( $op['op'] ) ? $op['op'] : '' ) . '</code>';
									if ( ! empty( $op['durable_hit'] ) ) {
										echo ' · durable';
									}
									if ( ! empty( $op['durable_detail'] ) ) {
										echo ' <span class="description">(' . esc_html( $op['durable_detail'] ) . ')</span>';
									}
									echo '</div>';
								}
							} else {
								echo '—';
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		}
		?>
		<h2>Response summary</h2>
		<textarea readonly rows="8" style="width:100%;font-family:Consolas,Monaco,monospace;font-size:12px;"><?php
			echo esc_textarea( wp_json_encode( isset( $entry['response'] ) ? $entry['response'] : array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		?></textarea>
		<?php
	}

	private function render_file_logs() {
		$files = Logger::list_files();
		$selected = '';
		if ( isset( $_GET['afe_log'] ) ) {
			$selected = sanitize_file_name( wp_unslash( $_GET['afe_log'] ) );
		}
		if ( $selected === '' && ! empty( $files ) ) {
			$selected = $files[0]['name'];
		}
		$contents = $selected !== '' ? Logger::read_file( $selected ) : null;
		?>
		<p>Daily file logs under <code><?php echo esc_html( Logger::dir() ); ?></code></p>
		<?php if ( empty( $files ) ) : ?>
			<p>No raw log files yet.</p>
			<?php
			return;
		endif;
		?>
		<form method="get" style="margin-bottom:1em">
			<input type="hidden" name="page" value="sentryprime-logs" />
			<input type="hidden" name="afe_tab" value="files" />
			<select name="afe_log" class="afe-auto-submit">
				<?php foreach ( $files as $file ) : ?>
					<option value="<?php echo esc_attr( $file['name'] ); ?>" <?php selected( $selected, $file['name'] ); ?>>
						<?php echo esc_html( $file['name'] . ' — ' . size_format( $file['size'] ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</form>
		<?php if ( $selected !== '' ) : ?>
			<form method="post" style="margin-bottom:1em" data-afe-confirm="Delete this log file?">
				<?php wp_nonce_field( 'sentryprime_settings' ); ?>
				<input type="hidden" name="afe_action" value="delete_log" />
				<input type="hidden" name="afe_log_file" value="<?php echo esc_attr( $selected ); ?>" />
				<button type="submit" class="button">Delete <?php echo esc_html( $selected ); ?></button>
			</form>
		<?php endif; ?>
		<?php if ( is_string( $contents ) && $contents !== '' ) : ?>
			<textarea readonly rows="28" style="width:100%;font-family:Consolas,Monaco,monospace;font-size:12px;"><?php echo esc_textarea( $contents ); ?></textarea>
		<?php endif; ?>
		<?php
	}
}
