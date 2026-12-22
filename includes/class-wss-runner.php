<?php
/**
 * Run lifecycle: create, stage, diff, apply, rollback, cancel, resume.
 *
 * @package WooStockSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the run lifecycle and the Action Scheduler batch callbacks.
 */
class WSS_Runner {

	/**
	 * Option name for the single-run mutex.
	 */
	const LOCK_OPTION = 'wss_active_run';

	/**
	 * Longest SKU that can be staged and matched, in characters: the width of wss_rows.sku and of
	 * the sku column in WooCommerce's product lookup table.
	 */
	const SKU_MAX_LENGTH = 100;

	/**
	 * Rows inserted per staging query.
	 */
	const STAGE_CHUNK = 250;

	/**
	 * The background action that drives each working status, used to tell a run that is waiting for
	 * its next action from one whose action died.
	 */
	const STAGE_HOOKS = array(
		'pending'      => 'wss_fetch_run',
		'fetching'     => 'wss_fetch_run',
		'diffing'      => 'wss_diff_batch',
		'applying'     => 'wss_apply_batch',
		'rolling_back' => 'wss_rollback_batch',
	);

	/**
	 * Constructor: register the background action callbacks.
	 */
	public function __construct() {
		add_action( 'wss_fetch_run', array( $this, 'handle_fetch' ) );
		add_action( 'wss_diff_batch', array( $this, 'handle_diff_batch' ) );
		add_action( 'wss_apply_batch', array( $this, 'handle_apply_batch' ) );
		add_action( 'wss_rollback_batch', array( $this, 'handle_rollback_batch' ) );
		add_action( 'wss_scheduled_fetch', array( $this, 'handle_scheduled_fetch' ) );
		add_action( 'update_option_wss_settings', array( $this, 'resync_schedule' ) );
		add_action( 'add_option_wss_settings', array( $this, 'resync_schedule' ) );
	}

	/**
	 * Create a new run row in the pending state.
	 *
	 * @param array $args trigger_type, source_type, source_ref, mapping, created_by.
	 * @return int|WP_Error New run ID, or WP_Error on failure.
	 */
	public function create_run( array $args ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'trigger_type' => 'manual',
				'source_type'  => 'upload',
				'source_ref'   => '',
				'mapping'      => array(),
				'created_by'   => 0,
			)
		);

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'wss_runs',
			array(
				'status'       => 'pending',
				'trigger_type' => $args['trigger_type'],
				'source_type'  => $args['source_type'],
				'source_ref'   => $args['source_ref'],
				'mapping'      => wp_json_encode( $args['mapping'] ),
				'created_by'   => (int) $args['created_by'],
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( ! $inserted ) {
			wss_log( 'Failed to create run row.', array( 'db_error' => $wpdb->last_error ) );
			return new WP_Error( 'db_error', __( 'The sync run could not be created.', 'woo-stock-sync' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a run's status (and optional extra columns).
	 *
	 * @param int    $run_id Run ID.
	 * @param string $status New status.
	 * @param array  $extra  Additional column => value pairs.
	 * @return void
	 */
	public function set_status( $run_id, $status, array $extra = array() ) {
		global $wpdb;

		$int_columns = array( 'rows_total', 'rows_planned', 'rows_skipped', 'rows_failed', 'rows_applied', 'created_by' );
		$data        = array_merge( array( 'status' => $status ), $extra );
		$formats     = array();
		foreach ( array_keys( $data ) as $column ) {
			$formats[] = in_array( $column, $int_columns, true ) ? '%d' : '%s';
		}

		$wpdb->update( $wpdb->prefix . 'wss_runs', $data, array( 'id' => (int) $run_id ), $formats, array( '%d' ) );
	}

	/**
	 * Move a run from one status to another only if it still has the first one.
	 *
	 * The check and the change are one UPDATE, so of several workers racing for the same
	 * transition exactly one gets true.
	 *
	 * @param int    $run_id Run ID.
	 * @param string $from   Status the run must have.
	 * @param string $to     New status.
	 * @return bool True when this call made the change.
	 */
	public function claim_status( $run_id, $from, $to ) {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}wss_runs SET status = %s WHERE id = %d AND status = %s",
				$to,
				(int) $run_id,
				$from
			)
		);

		return 1 === $updated;
	}

	/**
	 * Mark a run failed with a run-level error message and log it.
	 *
	 * @param int    $run_id  Run ID.
	 * @param string $message Friendly error message.
	 * @return void
	 */
	public function fail_run( $run_id, $message ) {
		$this->set_status(
			$run_id,
			'failed',
			array(
				'error'       => $message,
				'finished_at' => current_time( 'mysql', true ),
			)
		);

		$this->release_lock( $run_id );

		wss_log(
			'Run failed.',
			array(
				'run_id'  => (int) $run_id,
				'message' => $message,
			)
		);
	}

	/**
	 * Try to acquire the single-run lock for a run.
	 *
	 * The lock is one row in the options table, taken with a plain INSERT IGNORE: the unique key on
	 * option_name lets exactly one of several racing requests insert it. add_option() cannot be
	 * used for this. It skips its existence check when the per-request notoptions cache says the
	 * option is missing, and then writes with INSERT ... ON DUPLICATE KEY UPDATE, which overwrites
	 * a lock another process took in the meantime and reports success to both. A long-lived queue
	 * runner that read the lock as free earlier in the same process did exactly that.
	 *
	 * Re-entrant for the run that already holds it (so a resumed run can reacquire).
	 *
	 * @param int $run_id Run ID.
	 * @return bool True if the run now holds the lock.
	 */
	public function acquire_lock( $run_id ) {
		global $wpdb;

		$run_id = (int) $run_id;

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				self::LOCK_OPTION,
				(string) $run_id
			)
		);

		$this->flush_lock_cache();

		if ( 1 === $inserted ) {
			return true;
		}

		return $this->get_lock_holder() === $run_id;
	}

	/**
	 * The run ID currently holding the lock, or 0.
	 *
	 * Read from the table rather than through get_option(): another process takes and releases the
	 * lock, so a copy cached earlier in this request is exactly the value that is out of date.
	 *
	 * @return int
	 */
	public function get_lock_holder() {
		global $wpdb;

		$holder = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::LOCK_OPTION )
		);

		return (int) $holder;
	}

	/**
	 * Release the lock if it is held by the given run.
	 *
	 * The holder check and the delete are one statement, so a run can never delete a lock that
	 * another run took between the check and the delete.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	public function release_lock( $run_id ) {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				self::LOCK_OPTION,
				(string) (int) $run_id
			)
		);

		$this->flush_lock_cache();
	}

	/**
	 * Force-release the lock regardless of holder (stale-lock recovery).
	 *
	 * @return void
	 */
	public function force_release_lock() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );

		$this->flush_lock_cache();
	}

	/**
	 * Drop cached copies of the lock option after writing it with a direct query.
	 *
	 * @return void
	 */
	private function flush_lock_cache() {
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Whether a working run has stalled: no row progress for 10+ minutes and no pending action.
	 *
	 * Covers every working status, including a fetch whose action died before or while staging.
	 *
	 * @param object $run Run row.
	 * @return bool
	 */
	public function is_stalled( $run ) {
		$hooks = self::STAGE_HOOKS;

		if ( ! isset( $hooks[ $run->status ] ) ) {
			return false;
		}

		global $wpdb;

		$last = $wpdb->get_var(
			$wpdb->prepare( "SELECT MAX(updated_at) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d", (int) $run->id )
		);

		$reference = $last ? $last : $run->created_at;
		$idle_for  = time() - (int) strtotime( $reference . ' UTC' );
		if ( $idle_for < 10 * MINUTE_IN_SECONDS ) {
			return false;
		}

		if ( function_exists( 'as_has_scheduled_action' )
			&& as_has_scheduled_action( $hooks[ $run->status ], array( (int) $run->id ), 'woo-stock-sync' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether a stale lock can be released: held for 15+ minutes with no row progress.
	 *
	 * @return bool
	 */
	public function lock_is_stale() {
		$holder = $this->get_lock_holder();
		if ( ! $holder ) {
			return false;
		}

		$run = wss_get_run( $holder );
		if ( ! $run ) {
			return true;
		}

		global $wpdb;

		$last = $wpdb->get_var(
			$wpdb->prepare( "SELECT MAX(updated_at) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d", (int) $holder )
		);

		$reference = $last ? $last : $run->created_at;

		return ( time() - (int) strtotime( $reference . ' UTC' ) ) > 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * Recover a stalled run so it stops blocking later syncs.
	 *
	 * Diff, apply, and rollback batches keep their cursor in the database, so those stages are
	 * resumed by queueing the next batch. A fetch cannot be resumed: its staged rows may be partial
	 * and the remote file is gone, so a run that stalled while pending or fetching is marked failed
	 * and its partial rows are removed. Either way the run no longer counts as unfinished, which
	 * otherwise kept every later scheduled fetch skipping for good.
	 *
	 * @param object $run Run row.
	 * @return string|WP_Error 'resumed' or 'failed', or WP_Error (not_stalled, lock_held).
	 */
	public function recover_stalled_run( $run ) {
		if ( ! $this->is_stalled( $run ) ) {
			return new WP_Error( 'not_stalled', __( 'This run is not stalled.', 'woo-stock-sync' ) );
		}

		$run_id = (int) $run->id;

		if ( 'pending' === $run->status || 'fetching' === $run->status ) {
			$this->delete_rows( $run_id );
			$this->fail_run( $run_id, __( 'The feed fetch stopped before it finished, so this run cannot continue. Start a new sync.', 'woo-stock-sync' ) );
			return 'failed';
		}

		$holder = $this->get_lock_holder();
		if ( $holder && $holder !== $run_id ) {
			return new WP_Error( 'lock_held', __( 'A sync is already running. Wait for it to finish before starting another.', 'woo-stock-sync' ) );
		}

		// Apply and rollback batches take the lock themselves; the diff batch relies on the lock
		// taken at fetch time, which may have been released as stale since.
		if ( 'diffing' === $run->status && ! $this->acquire_lock( $run_id ) ) {
			return new WP_Error( 'lock_held', __( 'A sync is already running. Wait for it to finish before starting another.', 'woo-stock-sync' ) );
		}

		as_enqueue_async_action( self::STAGE_HOOKS[ $run->status ], array( $run_id ), 'woo-stock-sync' );

		wss_log(
			'Stalled run resumed.',
			array(
				'run_id' => $run_id,
				'status' => $run->status,
			),
			'warning'
		);

		return 'resumed';
	}

	/**
	 * Recover stalled runs that stopped before their preview (pending, fetching, diffing).
	 *
	 * Called before each scheduled fetch. Those stages never write to products, so recovering them
	 * unattended is safe; a stalled apply or rollback is left for the owner to resume.
	 *
	 * @return void
	 */
	public function recover_stalled_previews() {
		global $wpdb;

		$runs = $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}wss_runs WHERE status IN ( 'pending', 'fetching', 'diffing' ) ORDER BY id ASC"
		);

		foreach ( (array) $runs as $run ) {
			// Each outcome is logged by fail_run() or recover_stalled_run(); a run that is still
			// making progress comes back as not_stalled and is left alone.
			$this->recover_stalled_run( $run );
		}
	}

	/**
	 * Validate settings, create a run, and queue the fetch.
	 *
	 * @param string $trigger      Trigger type: manual|schedule|cli.
	 * @param int    $created_by   User ID (0 for schedule/CLI).
	 * @param string $override_url Optional URL that overrides the configured source.
	 * @return int|WP_Error Run ID, or WP_Error on failure.
	 */
	public function begin_run( $trigger = 'manual', $created_by = 0, $override_url = '' ) {
		$settings = wss_get_settings();
		$mapping  = $settings['mapping'];

		if ( '' === $mapping['sku'] ||
			( '' === $mapping['stock'] && '' === $mapping['regular_price'] && '' === $mapping['sale_price'] ) ) {
			return new WP_Error( 'invalid_settings', __( 'Configure the column mapping in Settings before running a sync.', 'woo-stock-sync' ) );
		}

		if ( '' !== $override_url || 'url' === $settings['source_type'] ) {
			$url = ( '' !== $override_url ) ? $override_url : $settings['feed_url'];
			if ( '' === $url ) {
				return new WP_Error( 'invalid_settings', __( 'No feed URL is configured.', 'woo-stock-sync' ) );
			}
			$source_type = 'url';
			$source_ref  = $url;
		} else {
			if ( '' === $settings['upload_path'] || ! file_exists( $settings['upload_path'] ) ) {
				return new WP_Error( 'invalid_settings', __( 'No uploaded feed file was found. Upload one in Settings.', 'woo-stock-sync' ) );
			}
			$source_type = 'upload';
			$source_ref  = $settings['upload_path'];
		}

		if ( $this->get_lock_holder() ) {
			return new WP_Error( 'lock_held', __( 'A sync is already running. Wait for it to finish before starting another.', 'woo-stock-sync' ) );
		}

		$run_id = $this->create_run(
			array(
				'trigger_type' => $trigger,
				'source_type'  => $source_type,
				'source_ref'   => $source_ref,
				'mapping'      => $mapping,
				'created_by'   => (int) $created_by,
			)
		);
		if ( is_wp_error( $run_id ) ) {
			return $run_id;
		}

		as_enqueue_async_action( 'wss_fetch_run', array( $run_id ), 'woo-stock-sync' );

		return $run_id;
	}

	/**
	 * Register/update/remove the recurring scheduled fetch to match the setting.
	 *
	 * Unschedules any existing action first, so exactly one recurring action exists and a changed
	 * interval reschedules cleanly.
	 *
	 * @param string $schedule manual|hourly|twicedaily|daily.
	 * @return void
	 */
	public function sync_schedule( $schedule ) {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		$intervals = array(
			'hourly'     => HOUR_IN_SECONDS,
			'twicedaily' => 12 * HOUR_IN_SECONDS,
			'daily'      => DAY_IN_SECONDS,
		);

		as_unschedule_all_actions( 'wss_scheduled_fetch', array(), 'woo-stock-sync' );

		if ( isset( $intervals[ $schedule ] ) ) {
			as_schedule_recurring_action(
				time() + $intervals[ $schedule ],
				$intervals[ $schedule ],
				'wss_scheduled_fetch',
				array(),
				'woo-stock-sync'
			);
		}
	}

	/**
	 * Re-sync the schedule whenever settings are saved.
	 *
	 * @return void
	 */
	public function resync_schedule() {
		$settings = wss_get_settings();
		$this->sync_schedule( $settings['schedule'] );
	}

	/**
	 * Recurring action: start a scheduled run from the saved settings.
	 *
	 * @return void
	 */
	public function handle_scheduled_fetch() {
		// A run whose background action died mid-fetch or mid-diff would otherwise hold the lock
		// and count as unfinished forever, silently stopping every later scheduled sync.
		$this->recover_stalled_previews();

		if ( $this->get_lock_holder() ) {
			wss_log(
				'Scheduled fetch skipped; a sync is already running.',
				array( 'holder' => $this->get_lock_holder() ),
				'warning'
			);
			return;
		}

		if ( $this->has_unfinished_scheduled_run() ) {
			wss_log( 'Scheduled fetch skipped; the previous scheduled run is not finished.', array(), 'warning' );
			return;
		}

		$run_id = $this->begin_run( 'schedule', 0 );

		if ( is_wp_error( $run_id ) ) {
			wss_log(
				'Scheduled fetch skipped.',
				array(
					'reason'  => $run_id->get_error_code(),
					'message' => $run_id->get_error_message(),
				),
				'warning'
			);
		}
	}

	/**
	 * Whether a prior scheduled run is still in a non-terminal state.
	 *
	 * @return bool
	 */
	private function has_unfinished_scheduled_run() {
		global $wpdb;

		$id = $wpdb->get_var(
			"SELECT id FROM {$wpdb->prefix}wss_runs WHERE trigger_type = 'schedule' AND status NOT IN ( 'applied', 'rolled_back', 'cancelled', 'failed' ) ORDER BY id DESC LIMIT 1"
		);

		return (int) $id > 0;
	}

	/**
	 * Cancel a previewed run so it can no longer be applied.
	 *
	 * @param int $run_id Run ID.
	 * @return bool True if the run was cancelled.
	 */
	public function cancel_run( $run_id ) {
		$run = wss_get_run( $run_id );
		if ( ! $run || 'previewed' !== $run->status ) {
			return false;
		}

		// An apply may have taken the run out of previewed since it was read; that apply wins.
		if ( ! $this->claim_status( $run_id, 'previewed', 'cancelled' ) ) {
			return false;
		}

		$this->set_status( $run_id, 'cancelled', array( 'finished_at' => current_time( 'mysql', true ) ) );
		$this->release_lock( $run_id );

		return true;
	}

	/**
	 * Background action: fetch the feed and stage its rows.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	public function handle_fetch( $run_id ) {
		$run = wss_get_run( $run_id );
		if ( ! $run || 'pending' !== $run->status ) {
			return; // Only a pending run is fetched; keeps re-runs idempotent.
		}

		// `wp wss fetch` runs the fetch itself while the queued action for the same run may start
		// in a queue runner. The lock is re-entrant for one run, so it cannot keep the two apart;
		// only the worker whose update moves the run out of pending stages the feed. Without this
		// both staged every row and the preview listed each SKU twice.
		if ( ! $this->claim_status( $run_id, 'pending', 'fetching' ) ) {
			return;
		}

		if ( ! $this->acquire_lock( $run_id ) ) {
			$this->fail_run( $run_id, __( 'Another sync is already running. This run was not started.', 'woo-stock-sync' ) );
			return;
		}

		wss_log( 'Run started fetching.', array( 'run_id' => (int) $run_id ), 'info' );

		$settings = wss_get_settings();
		$mapping  = json_decode( $run->mapping, true );
		if ( ! is_array( $mapping ) ) {
			$mapping = $settings['mapping'];
		}

		$feed   = new WSS_Feed();
		$source = $feed->open_run_source( $run->source_type, $run->source_ref, $settings );
		if ( is_wp_error( $source ) ) {
			$this->fail_run( $run_id, $source->get_error_message() );
			return;
		}

		$buffer = array();
		$staged = true;
		$emit   = function ( $row ) use ( &$buffer, &$staged, $run_id ) {
			$buffer[] = self::prepare_staged_row( $row );
			if ( count( $buffer ) >= self::STAGE_CHUNK ) {
				// Once a chunk is lost the run is going to fail; stop writing more rows.
				$staged = $staged && $this->insert_rows( $run_id, $buffer );
				$buffer = array();
			}
		};

		$result = $feed->parse( $source, $mapping, $settings, $emit );

		if ( ! empty( $buffer ) && $staged ) {
			$staged = $this->insert_rows( $run_id, $buffer );
		}

		if ( $source['temp'] && file_exists( $source['path'] ) ) {
			wp_delete_file( $source['path'] );
		}

		if ( is_wp_error( $result ) ) {
			$this->delete_rows( $run_id );
			$this->fail_run( $run_id, $result->get_error_message() );
			return;
		}

		// A chunk that failed to insert would leave up to STAGE_CHUNK feed rows out of the preview
		// with nothing on the run screen to say so; fail the run instead of previewing a partial feed.
		if ( ! $staged ) {
			$this->delete_rows( $run_id );
			$this->fail_run( $run_id, __( 'Some feed rows could not be saved for the preview, so the run was stopped. Details are in WooCommerce > Status > Logs (source: woo-stock-sync).', 'woo-stock-sync' ) );
			return;
		}

		$this->set_status( $run_id, 'diffing', array( 'rows_total' => (int) $result ) );
		as_enqueue_async_action( 'wss_diff_batch', array( $run_id ), 'woo-stock-sync' );

		wss_log(
			'Run staged and queued for diff.',
			array(
				'run_id'     => (int) $run_id,
				'rows_total' => (int) $result,
			),
			'info'
		);
	}

	/**
	 * Background action: diff a batch of staged rows against current product data.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	public function handle_diff_batch( $run_id ) {
		$run = wss_get_run( $run_id );
		if ( ! $run || 'diffing' !== $run->status ) {
			return;
		}

		global $wpdb;

		$batch = (int) apply_filters( 'wss_batch_size', WSS_DEFAULT_BATCH_SIZE );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, sku, new_values FROM {$wpdb->prefix}wss_rows WHERE run_id = %d AND status = 'staged' ORDER BY id ASC LIMIT %d",
				$run_id,
				$batch
			)
		);

		foreach ( (array) $rows as $row ) {
			// Isolate per-row failures: a product whose CRUD read throws (a hook from another
			// plugin, a corrupt product) must not abort the batch and strand the run in 'diffing'
			// with no pending action. Mirror the apply/rollback try/catch so the cursor advances.
			try {
				$this->diff_row( $row );
			} catch ( \Throwable $error ) {
				wss_log(
					'Diff failed for a row.',
					array(
						'row_id' => (int) $row->id,
						'error'  => $error->getMessage(),
					)
				);
				$this->update_row(
					$row->id,
					array(
						'status'  => 'failed',
						'reason'  => 'wc_error',
						'message' => $error->getMessage(),
					)
				);
			}
		}

		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d AND status = 'staged'",
				$run_id
			)
		);

		if ( $remaining > 0 ) {
			as_enqueue_async_action( 'wss_diff_batch', array( $run_id ), 'woo-stock-sync' );
			return;
		}

		$this->finalize_preview( $run_id );
	}

	/**
	 * Diff one staged row: resolve its SKU and compute its planned action.
	 *
	 * @param object $row Row with id, sku, new_values.
	 * @return void
	 */
	private function diff_row( $row ) {
		$new_values = json_decode( $row->new_values, true );
		if ( ! is_array( $new_values ) ) {
			$new_values = array();
		}

		$product_id = wc_get_product_id_by_sku( $row->sku );
		if ( ! $product_id ) {
			$this->update_row(
				$row->id,
				array(
					'status'  => 'skipped',
					'reason'  => 'unknown_sku',
					'message' => __( 'No product matches this SKU.', 'woo-stock-sync' ),
				)
			);
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			$this->update_row(
				$row->id,
				array(
					'product_id' => $product_id,
					'status'     => 'skipped',
					'reason'     => 'unknown_sku',
					'message'    => __( 'The matched product could not be loaded.', 'woo-stock-sync' ),
				)
			);
			return;
		}

		if ( $this->is_locked( $product ) ) {
			$this->update_row(
				$row->id,
				array(
					'product_id' => $product_id,
					'status'     => 'skipped',
					'reason'     => 'locked',
					'message'    => __( 'This product is locked from stock sync.', 'woo-stock-sync' ),
				)
			);
			return;
		}

		$diff = $this->compute_field_diff( $product, $new_values );

		$this->update_row(
			$row->id,
			array(
				'product_id'     => $product_id,
				'current_values' => wp_json_encode( $diff['current'] ),
				'status'         => $diff['status'],
				'reason'         => $diff['reason'],
				'message'        => $diff['message'],
			)
		);
	}

	/**
	 * Compare a product's current values to the feed's new values.
	 *
	 * @param WC_Product $product    Product.
	 * @param array      $new_values Field => new value.
	 * @return array status, reason, message, current (field => current value).
	 */
	private function compute_field_diff( $product, array $new_values ) {
		$current         = array();
		$changed         = false;
		$applicable      = 0;
		$stock_skipped   = false;
		$stock_by_parent = false;

		foreach ( $new_values as $field => $new ) {
			if ( 'stock' === $field ) {
				if ( ! $this->manages_own_stock( $product ) ) {
					$stock_skipped   = true;
					$stock_by_parent = (bool) $product->managing_stock();
					continue;
				}
				$cur              = $product->get_stock_quantity();
				$current['stock'] = $cur;
				++$applicable;
				if ( null === $cur || (float) $cur !== (float) $new ) {
					$changed = true;
				}
			} elseif ( 'regular_price' === $field ) {
				$cur                      = $product->get_regular_price( 'edit' );
				$current['regular_price'] = $cur;
				++$applicable;
				if ( ! $this->price_equals( $cur, $new ) ) {
					$changed = true;
				}
			} elseif ( 'sale_price' === $field ) {
				$cur                   = $product->get_sale_price( 'edit' );
				$current['sale_price'] = $cur;
				++$applicable;
				if ( '' === $new ) {
					if ( '' !== (string) $cur ) {
						$changed = true;
					}
				} elseif ( ! $this->price_equals( $cur, $new ) ) {
					$changed = true;
				}
			}
		}

		$prices = $this->price_conflict( $product, $new_values );
		if ( null !== $prices ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'invalid_sale_price',
				'message' => sprintf(
					/* translators: 1: sale price the product would have, 2: regular price it would have. */
					__( 'The product would be left with a sale price of %1$s, which is not lower than its regular price of %2$s. Map both prices, or correct the one in the store.', 'woo-stock-sync' ),
					$prices['sale_price'],
					$prices['regular_price']
				),
				'current' => $current,
			);
		}

		if ( 0 === $applicable ) {
			if ( $stock_by_parent ) {
				return array(
					'status'  => 'skipped',
					'reason'  => 'stock_managed_by_parent',
					'message' => __( "This variation's stock is managed by its parent product, so it is not changed here. Map the parent product's SKU to sync the shared stock.", 'woo-stock-sync' ),
					'current' => $current,
				);
			}
			if ( $stock_skipped ) {
				return array(
					'status'  => 'skipped',
					'reason'  => 'stock_not_managed',
					'message' => __( 'This product does not manage stock, so there is nothing to change.', 'woo-stock-sync' ),
					'current' => $current,
				);
			}
			return array(
				'status'  => 'no_change',
				'reason'  => '',
				'message' => '',
				'current' => $current,
			);
		}

		if ( $changed ) {
			$message = '';
			if ( $stock_by_parent ) {
				$message = __( 'Stock is managed by the parent product and will be left unchanged.', 'woo-stock-sync' );
			} elseif ( $stock_skipped ) {
				$message = __( 'Stock is not managed for this product and will be left unchanged.', 'woo-stock-sync' );
			}

			return array(
				'status'  => 'planned',
				'reason'  => '',
				'message' => $message,
				'current' => $current,
			);
		}

		return array(
			'status'  => 'no_change',
			'reason'  => '',
			'message' => '',
			'current' => $current,
		);
	}

	/**
	 * The prices a product would be left with when they break the sale-below-regular rule.
	 *
	 * The feed check only sees a row's own cells, so it can compare the two prices only when the
	 * feed carries both. A feed that maps just the sale price (or just the regular price) is
	 * checked here against the price the product keeps: otherwise a sale price at or above the
	 * existing regular price was written, which WooCommerce stores but never treats as a sale.
	 * Only rows that change a price are checked, so a product already in that state still gets
	 * its stock updated.
	 *
	 * @param WC_Product $product    Product.
	 * @param array      $new_values Field => new value.
	 * @return array|null regular_price and sale_price the product would hold, or null when fine.
	 */
	private function price_conflict( $product, array $new_values ) {
		if ( ! array_key_exists( 'regular_price', $new_values ) && ! array_key_exists( 'sale_price', $new_values ) ) {
			return null;
		}

		$current_regular = (string) $product->get_regular_price( 'edit' );
		$current_sale    = (string) $product->get_sale_price( 'edit' );
		$regular         = array_key_exists( 'regular_price', $new_values ) ? (string) $new_values['regular_price'] : $current_regular;
		$sale            = array_key_exists( 'sale_price', $new_values ) ? (string) $new_values['sale_price'] : $current_sale;

		if ( $this->price_equals( $current_regular, $regular ) && $this->price_equals( $current_sale, $sale ) ) {
			return null;
		}

		if ( '' === $sale || '' === $regular || (float) $sale < (float) $regular ) {
			return null;
		}

		return array(
			'regular_price' => $regular,
			'sale_price'    => $sale,
		);
	}

	/**
	 * Whether a product manages its own stock quantity.
	 *
	 * A variation set to inherit stock from its parent still reports managing_stock() as truthy
	 * ('parent') and reads the parent's quantity, but set_stock_quantity() on it only writes the
	 * variation's own unused meta: the shared stock never changes and the row would be "applied"
	 * on every run. Such variations are treated like products that do not manage stock.
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private function manages_own_stock( $product ) {
		return (bool) $product->managing_stock()
			&& (int) $product->get_stock_managed_by_id() === (int) $product->get_id();
	}

	/**
	 * Whether a product (or its parent, for a variation) is locked from stock sync.
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private function is_locked( $product ) {
		if ( 'yes' === get_post_meta( $product->get_id(), '_wss_locked', true ) ) {
			return true;
		}

		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id && 'yes' === get_post_meta( $parent_id, '_wss_locked', true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether two price values are equal once normalized.
	 *
	 * @param mixed $a First value.
	 * @param mixed $b Second value.
	 * @return bool
	 */
	private function price_equals( $a, $b ) {
		return wc_format_decimal( (string) $a, false, true ) === wc_format_decimal( (string) $b, false, true );
	}

	/**
	 * Finalize a diffed run: total the counts and move it to previewed.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	private function finalize_preview( $run_id ) {
		$counts = $this->count_rows( $run_id );

		$this->set_status(
			$run_id,
			'previewed',
			array(
				'rows_planned' => $counts['planned'],
				'rows_skipped' => $counts['skipped'],
				'rows_failed'  => $counts['failed'],
			)
		);

		// A previewed run awaiting review must not hold the lock.
		$this->release_lock( $run_id );

		// Scheduled runs may auto-apply when the owner has opted in.
		$run = wss_get_run( $run_id );
		if ( $run && 'schedule' === $run->trigger_type ) {
			$settings = wss_get_settings();
			if ( 'auto_apply' === $settings['scheduled_mode'] ) {
				as_enqueue_async_action( 'wss_apply_batch', array( $run_id ), 'woo-stock-sync' );
			}
		}

		wss_log(
			'Run previewed.',
			array(
				'run_id' => (int) $run_id,
				'counts' => $counts,
			),
			'info'
		);
	}

	/**
	 * Count a run's rows grouped into status buckets.
	 *
	 * @param int $run_id Run ID.
	 * @return array Bucket => count.
	 */
	public function count_rows( $run_id ) {
		global $wpdb;

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}wss_rows WHERE run_id = %d GROUP BY status",
				$run_id
			),
			ARRAY_A
		);

		$map = array();
		foreach ( (array) $results as $result ) {
			$map[ $result['status'] ] = (int) $result['n'];
		}

		$buckets = array( 'planned', 'no_change', 'skipped', 'failed', 'applied', 'apply_failed', 'rolled_back', 'rollback_failed' );
		$counts  = array();
		foreach ( $buckets as $bucket ) {
			$counts[ $bucket ] = isset( $map[ $bucket ] ) ? $map[ $bucket ] : 0;
		}

		return $counts;
	}

	/**
	 * Background action: apply a batch of planned rows via WooCommerce CRUD.
	 *
	 * Runs only from previewed (first batch) or applying (resume). The cursor is derived from the
	 * remaining planned rows, so a batch that dies mid-way resumes with no row applied twice.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	public function handle_apply_batch( $run_id ) {
		$run = wss_get_run( $run_id );
		if ( ! $run || ! in_array( $run->status, array( 'previewed', 'applying' ), true ) ) {
			return;
		}

		if ( ! $this->acquire_lock( $run_id ) ) {
			wss_log(
				'Apply skipped; the sync lock is held by another run.',
				array(
					'run_id' => (int) $run_id,
					'holder' => $this->get_lock_holder(),
				),
				'warning'
			);
			return;
		}

		// Moving out of previewed is one conditional update, so an apply that starts while the
		// owner cancels the same preview cannot overwrite the cancellation and write products.
		if ( 'previewed' === $run->status && ! $this->claim_status( $run_id, 'previewed', 'applying' ) ) {
			$run = wss_get_run( $run_id );

			if ( ! $run || 'applying' !== $run->status ) {
				$this->release_lock( $run_id );
				return;
			}
		}

		global $wpdb;

		$batch = (int) apply_filters( 'wss_batch_size', WSS_DEFAULT_BATCH_SIZE );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wss_rows WHERE run_id = %d AND status = 'planned' ORDER BY id ASC LIMIT %d",
				$run_id,
				$batch
			)
		);

		foreach ( (array) $rows as $row ) {
			$this->apply_row( $row );
		}

		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d AND status = 'planned'",
				$run_id
			)
		);

		if ( $remaining > 0 ) {
			as_enqueue_async_action( 'wss_apply_batch', array( $run_id ), 'woo-stock-sync' );
			return;
		}

		$this->finalize_applied( $run_id );
	}

	/**
	 * Apply one planned row. A thrown error is caught and recorded; the batch continues.
	 *
	 * @param object $row Row.
	 * @return void
	 */
	private function apply_row( $row ) {
		$new_values = json_decode( $row->new_values, true );
		$new_values = is_array( $new_values ) ? $new_values : array();

		$product = wc_get_product( (int) $row->product_id );
		if ( ! $product ) {
			$this->update_row(
				$row->id,
				array(
					'status'  => 'apply_failed',
					'reason'  => 'wc_error',
					'message' => __( 'The product could not be loaded.', 'woo-stock-sync' ),
				)
			);
			return;
		}

		// Re-check the lock at apply time: a product may have been locked after the preview.
		if ( $this->is_locked( $product ) ) {
			$this->update_row(
				$row->id,
				array(
					'status'  => 'skipped',
					'reason'  => 'locked',
					'message' => __( 'This product is locked from stock sync.', 'woo-stock-sync' ),
				)
			);
			return;
		}

		$prior = $this->snapshot_product( (int) $row->run_id, $product );

		try {
			$stock = null;
			if ( array_key_exists( 'stock', $new_values ) ) {
				$stock = WSS_Stock_Write::plan(
					$new_values['stock'],
					$this->previewed_stock( $row ),
					isset( $prior['stock_quantity'] ) ? $prior['stock_quantity'] : null
				);
			}

			$this->write_values( $product, $new_values, $stock );
			$product->save();

			$applied = array(
				'status'  => 'applied',
				'reason'  => '',
				'message' => '',
			);

			// The row's new_values is what rollback undoes, so it must hold what was really
			// written. Stock the preview did not change was left alone: drop it from the record.
			if ( $stock && ! $stock['write'] ) {
				unset( $new_values['stock'] );
				$applied['new_values'] = wp_json_encode( $new_values );
			}

			// Stock moved between the preview and the apply and that movement was kept, so the
			// quantity written differs from the feed's. Record the written value and say why.
			if ( $stock && $stock['write'] && 0 !== $stock['drift'] && $this->manages_own_stock( $product ) ) {
				$feed_stock            = $new_values['stock'];
				$new_values['stock']   = $stock['value'];
				$applied['new_values'] = wp_json_encode( $new_values );
				$applied['message']    = sprintf(
					/* translators: 1: signed stock change since the preview, e.g. -3, 2: feed quantity, 3: quantity written. */
					__( 'Stock changed by %1$s between the preview and the apply, and that change was kept: the feed value %2$s was applied as %3$s.', 'woo-stock-sync' ),
					( $stock['drift'] > 0 ? '+' : '' ) . $stock['drift'],
					$feed_stock,
					$stock['value']
				);
			}

			$this->update_row( $row->id, $applied );
		} catch ( \Throwable $error ) {
			wss_log(
				'Apply failed for a row.',
				array(
					'row_id' => (int) $row->id,
					'error'  => $error->getMessage(),
				)
			);
			$this->update_row(
				$row->id,
				array(
					'status'  => 'apply_failed',
					'reason'  => 'wc_error',
					'message' => $error->getMessage(),
				)
			);
		}
	}

	/**
	 * Capture a product's prior values once per run, before the first write.
	 *
	 * Insert-once via the unique (run_id, product_id) key, so a resumed batch never overwrites the
	 * true prior value that rollback depends on.
	 *
	 * The stored snapshot is read back and returned, so a resumed batch works from the values the
	 * product held before the run first touched it, not from values the run already wrote.
	 *
	 * @param int        $run_id  Run ID.
	 * @param WC_Product $product Product.
	 * @return array Prior values (manages_stock, stock_quantity, regular_price, sale_price).
	 */
	private function snapshot_product( $run_id, $product ) {
		global $wpdb;

		$manages = $this->manages_own_stock( $product );
		$prior   = array(
			// Recorded so rollback can tell a managed-but-unset (null) quantity apart from a product
			// that was not managing stock at all; both read back as null on their own.
			'manages_stock'  => $manages,
			'stock_quantity' => $manages ? $product->get_stock_quantity() : null,
			'regular_price'  => $product->get_regular_price( 'edit' ),
			'sale_price'     => $product->get_sale_price( 'edit' ),
		);

		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}wss_snapshots (run_id, product_id, prior_values, restored) VALUES (%d, %d, %s, 0)",
				(int) $run_id,
				(int) $product->get_id(),
				wp_json_encode( $prior )
			)
		);

		if ( false === $result ) {
			wss_log(
				'Failed to write a product snapshot.',
				array(
					'run_id'     => (int) $run_id,
					'product_id' => (int) $product->get_id(),
					'db_error'   => $wpdb->last_error,
				)
			);
			return $prior;
		}

		$stored = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT prior_values FROM {$wpdb->prefix}wss_snapshots WHERE run_id = %d AND product_id = %d",
				(int) $run_id,
				(int) $product->get_id()
			)
		);
		$stored = is_string( $stored ) ? json_decode( $stored, true ) : null;

		return is_array( $stored ) ? $stored : $prior;
	}

	/**
	 * The stock quantity a row's product held when the run was previewed.
	 *
	 * @param object $row Row (current_values is the JSON the diff recorded).
	 * @return int|float|null Quantity, or null when the diff recorded none.
	 */
	private function previewed_stock( $row ) {
		$current = isset( $row->current_values ) ? json_decode( (string) $row->current_values, true ) : null;

		if ( ! is_array( $current ) || ! array_key_exists( 'stock', $current ) ) {
			return null;
		}

		return $current['stock'];
	}

	/**
	 * Write mapped values onto a product via CRUD setters.
	 *
	 * Stock is written from its plan ({@see WSS_Stock_Write::plan()}) rather than the raw feed
	 * value, and only on a product that manages its own stock.
	 *
	 * @param WC_Product $product    Product.
	 * @param array      $new_values Field => value.
	 * @param array|null $stock      Stock plan, or null when the row has no stock value.
	 * @return void
	 */
	private function write_values( $product, array $new_values, $stock = null ) {
		foreach ( $new_values as $field => $value ) {
			if ( 'stock' === $field ) {
				if ( $stock && $stock['write'] && $this->manages_own_stock( $product ) ) {
					$product->set_stock_quantity( $stock['value'] );
				}
			} elseif ( 'regular_price' === $field ) {
				$product->set_regular_price( $value );
			} elseif ( 'sale_price' === $field ) {
				$product->set_sale_price( '' === $value ? '' : $value );
			}
		}
	}

	/**
	 * Finalize an applied run: total the counts, mark applied, and release the lock.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	private function finalize_applied( $run_id ) {
		$counts = $this->count_rows( $run_id );

		$this->set_status(
			$run_id,
			'applied',
			array(
				'rows_planned' => $counts['planned'],
				'rows_applied' => $counts['applied'],
				'rows_skipped' => $counts['skipped'],
				'rows_failed'  => $counts['failed'] + $counts['apply_failed'],
				'finished_at'  => current_time( 'mysql', true ),
			)
		);

		$this->release_lock( $run_id );

		wss_log(
			'Run applied.',
			array(
				'run_id' => (int) $run_id,
				'counts' => $counts,
			),
			'info'
		);
	}

	/**
	 * The ID of the run applied most recently, or 0.
	 *
	 * Ordered by when the apply finished, not by run ID: a preview can be applied after a newer
	 * run was, and then the older run's changes are the ones on top. Rolling back the newer run
	 * first would undo the wrong layer, and the later rollback of the older run would restore
	 * the values the newer run wrote instead of the ones before both.
	 *
	 * @return int
	 */
	public function latest_applied_run_id() {
		global $wpdb;

		$id = $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}wss_runs WHERE status = 'applied' ORDER BY finished_at DESC, id DESC LIMIT 1" );

		return (int) $id;
	}

	/**
	 * Background action: roll a run back from its snapshots, in batches.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	public function handle_rollback_batch( $run_id ) {
		$run = wss_get_run( $run_id );
		if ( ! $run || ! in_array( $run->status, array( 'applied', 'rolling_back' ), true ) ) {
			return;
		}

		if ( 'applied' === $run->status && $this->latest_applied_run_id() !== (int) $run_id ) {
			return; // Only the most recent applied run can be rolled back.
		}

		if ( ! $this->acquire_lock( $run_id ) ) {
			wss_log(
				'Rollback skipped; the sync lock is held by another run.',
				array(
					'run_id' => (int) $run_id,
					'holder' => $this->get_lock_holder(),
				),
				'warning'
			);
			return;
		}

		if ( 'applied' === $run->status ) {
			$this->set_status( $run_id, 'rolling_back' );
		}

		global $wpdb;

		$batch = (int) apply_filters( 'wss_batch_size', WSS_DEFAULT_BATCH_SIZE );
		$snaps = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wss_snapshots WHERE run_id = %d AND restored = 0 ORDER BY id ASC LIMIT %d",
				$run_id,
				$batch
			)
		);

		foreach ( (array) $snaps as $snap ) {
			$this->rollback_snapshot( $run_id, $snap );
		}

		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wss_snapshots WHERE run_id = %d AND restored = 0",
				$run_id
			)
		);

		if ( $remaining > 0 ) {
			as_enqueue_async_action( 'wss_rollback_batch', array( $run_id ), 'woo-stock-sync' );
			return;
		}

		$this->set_status( $run_id, 'rolled_back', array( 'finished_at' => current_time( 'mysql', true ) ) );
		$this->release_lock( $run_id );

		wss_log( 'Run rolled back.', array( 'run_id' => (int) $run_id ), 'info' );
	}

	/**
	 * Undo one product's changes from its snapshot. Marks the snapshot processed either way.
	 *
	 * Only the fields the run wrote are touched, and changes made to the product after the apply
	 * (orders reducing stock, hand-edited prices) are kept; {@see WSS_Rollback_Plan} decides the
	 * values. What was kept or adjusted is recorded on the row with reason changed_since_apply.
	 *
	 * @param int    $run_id Run ID.
	 * @param object $snap   Snapshot row.
	 * @return void
	 */
	private function rollback_snapshot( $run_id, $snap ) {
		$prior      = json_decode( $snap->prior_values, true );
		$prior      = is_array( $prior ) ? $prior : array();
		$product_id = (int) $snap->product_id;

		$this->mark_snapshot_restored( $snap->id );

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			$this->set_rollback_row_status( $run_id, $product_id, 'rollback_failed', 'product_missing', __( 'The product no longer exists.', 'woo-stock-sync' ) );
			return;
		}

		try {
			$plan = WSS_Rollback_Plan::plan(
				$prior,
				$this->applied_values( $run_id, $product_id ),
				array(
					'manages_stock'  => $product->managing_stock(),
					'stock_quantity' => $product->get_stock_quantity(),
					'regular_price'  => $product->get_regular_price( 'edit' ),
					'sale_price'     => $product->get_sale_price( 'edit' ),
				)
			);

			if ( ! empty( $plan['set'] ) ) {
				if ( array_key_exists( 'stock_quantity', $plan['set'] ) ) {
					$product->set_stock_quantity( $plan['set']['stock_quantity'] );
				}
				if ( array_key_exists( 'regular_price', $plan['set'] ) ) {
					$product->set_regular_price( $plan['set']['regular_price'] );
				}
				if ( array_key_exists( 'sale_price', $plan['set'] ) ) {
					$product->set_sale_price( $plan['set']['sale_price'] );
				}
				$product->save();
			}

			if ( empty( $plan['changes'] ) ) {
				$this->set_rollback_row_status( $run_id, $product_id, 'rolled_back', '', '' );
				return;
			}

			$this->set_rollback_row_status( $run_id, $product_id, 'rolled_back', 'changed_since_apply', $this->describe_rollback_changes( $plan['changes'] ) );

			wss_log(
				'Rollback kept changes made after the apply.',
				array(
					'run_id'     => (int) $run_id,
					'product_id' => $product_id,
					'changes'    => $plan['changes'],
				),
				'info'
			);
		} catch ( \Throwable $error ) {
			wss_log(
				'Rollback failed for a product.',
				array(
					'run_id'     => (int) $run_id,
					'product_id' => $product_id,
					'error'      => $error->getMessage(),
				)
			);
			$this->set_rollback_row_status( $run_id, $product_id, 'rollback_failed', 'wc_error', $error->getMessage() );
		}
	}

	/**
	 * The values a run wrote to a product, merged from its applied rows in apply order.
	 *
	 * More than one row can resolve to the same product (SKUs the database collation treats as
	 * equal, such as ones that differ only in accents), and the last row applied is what the
	 * product was left holding.
	 *
	 * @param int $run_id     Run ID.
	 * @param int $product_id Product ID.
	 * @return array Field => value written (stock, regular_price, sale_price); empty when none.
	 */
	private function applied_values( $run_id, $product_id ) {
		global $wpdb;

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT new_values FROM {$wpdb->prefix}wss_rows WHERE run_id = %d AND product_id = %d AND status = 'applied' ORDER BY id ASC",
				(int) $run_id,
				(int) $product_id
			)
		);

		$applied = array();
		foreach ( (array) $rows as $json ) {
			$values = json_decode( (string) $json, true );
			if ( is_array( $values ) ) {
				$applied = array_merge( $applied, array_intersect_key( $values, array_flip( array( 'stock', 'regular_price', 'sale_price' ) ) ) );
			}
		}

		return $applied;
	}

	/**
	 * A row message describing the fields a rollback kept or adjusted.
	 *
	 * @param array $changes Field => change, from {@see WSS_Rollback_Plan::plan()}.
	 * @return string
	 */
	private function describe_rollback_changes( array $changes ) {
		$labels = array(
			'stock'         => __( 'Stock', 'woo-stock-sync' ),
			'regular_price' => __( 'Regular price', 'woo-stock-sync' ),
			'sale_price'    => __( 'Sale price', 'woo-stock-sync' ),
		);

		$parts = array();
		foreach ( $changes as $field => $change ) {
			$label = isset( $labels[ $field ] ) ? $labels[ $field ] : $field;
			if ( isset( $change['delta'] ) ) {
				$parts[] = sprintf(
					/* translators: 1: field label, 2: signed change in quantity, e.g. -3. */
					__( '%1$s changed by %2$s after the sync; that change was kept.', 'woo-stock-sync' ),
					$label,
					( $change['delta'] > 0 ? '+' : '' ) . $change['delta']
				);
			} else {
				$parts[] = sprintf(
					/* translators: %s: field label. */
					__( '%s was changed after the sync and was left as is.', 'woo-stock-sync' ),
					$label
				);
			}
		}

		return implode( ' ', $parts );
	}

	/**
	 * Mark a snapshot as restored so the cursor advances.
	 *
	 * @param int $snapshot_id Snapshot ID.
	 * @return void
	 */
	private function mark_snapshot_restored( $snapshot_id ) {
		global $wpdb;

		$wpdb->update( $wpdb->prefix . 'wss_snapshots', array( 'restored' => 1 ), array( 'id' => (int) $snapshot_id ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * Update the applied row for a product to a rollback status.
	 *
	 * @param int    $run_id     Run ID.
	 * @param int    $product_id Product ID.
	 * @param string $status     New row status.
	 * @param string $reason     Reason.
	 * @param string $message    Message.
	 * @return void
	 */
	private function set_rollback_row_status( $run_id, $product_id, $status, $reason, $message ) {
		global $wpdb;

		$wpdb->update(
			$wpdb->prefix . 'wss_rows',
			array(
				'status'     => $status,
				'reason'     => $reason,
				'message'    => $message,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'run_id'     => (int) $run_id,
				'product_id' => (int) $product_id,
				'status'     => 'applied',
			),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d', '%d', '%s' )
		);
	}

	/**
	 * How many rows have reached a terminal status for the run's current stage.
	 *
	 * @param object $run Run row.
	 * @return int
	 */
	public function count_processed( $run ) {
		global $wpdb;

		$run_id = (int) $run->id;

		switch ( $run->status ) {
			case 'fetching':
				return (int) $wpdb->get_var(
					$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d", $run_id )
				);
			case 'diffing':
				$pending = (int) $wpdb->get_var(
					$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d AND status = 'staged'", $run_id )
				);
				return max( 0, (int) $run->rows_total - $pending );
			case 'applying':
				$pending = (int) $wpdb->get_var(
					$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d AND status = 'planned'", $run_id )
				);
				return max( 0, (int) $run->rows_total - $pending );
			case 'rolling_back':
				return (int) $wpdb->get_var(
					$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_snapshots WHERE run_id = %d AND restored = 1", $run_id )
				);
			default:
				return (int) $run->rows_total;
		}
	}

	/**
	 * Update a single row.
	 *
	 * @param int   $row_id Row ID.
	 * @param array $data   Column => value.
	 * @return void
	 */
	private function update_row( $row_id, array $data ) {
		global $wpdb;

		// The message is often an exception's text from WooCommerce or another plugin. $wpdb
		// refuses the whole update when a value holds bytes that are not valid UTF-8, and a row
		// whose update is refused keeps its status, so the batch loop picked it up again forever
		// and the run never left diffing or applying. Keep only valid text, at a readable length.
		if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
			$data['message'] = self::truncate_chars( self::to_utf8( $data['message'] ), 1000 );
		}

		$data['updated_at'] = current_time( 'mysql', true );

		$formats = array();
		foreach ( array_keys( $data ) as $column ) {
			$formats[] = ( 'product_id' === $column ) ? '%d' : '%s';
		}

		$updated = $wpdb->update( $wpdb->prefix . 'wss_rows', $data, array( 'id' => (int) $row_id ), $formats, array( '%d' ) );

		if ( false === $updated ) {
			wss_log(
				'Failed to update a row.',
				array(
					'row_id'   => (int) $row_id,
					'db_error' => $wpdb->last_error,
				)
			);
		}
	}

	/**
	 * Make a parsed row safe to stage and to match.
	 *
	 * The rows are inserted 250 to a query, and wpdb refuses a whole query that holds bytes which
	 * are not valid UTF-8, so one Windows-1252 cell (a "€" in a price, an accented SKU from an
	 * Excel export) used to drop every row of its chunk from the preview. Every stored string is
	 * therefore valid UTF-8, with invalid bytes replaced by U+FFFD. A SKU that was not valid UTF-8,
	 * or is longer than the column and WooCommerce's lookup table can hold, cannot be matched
	 * reliably (a cut-down SKU can resolve to a different product), so a row that would otherwise
	 * be matched fails with reason invalid_sku instead.
	 *
	 * @param array $row Row result from {@see WSS_Feed::map_and_validate_row()}.
	 * @return array The row, ready for {@see WSS_Runner::insert_rows()}.
	 */
	public static function prepare_staged_row( array $row ) {
		$sku     = isset( $row['sku'] ) ? (string) $row['sku'] : '';
		$valid   = self::is_utf8( $sku );
		$cleaned = self::truncate_chars( self::to_utf8( $sku ), self::SKU_MAX_LENGTH );
		$too_big = $valid && $cleaned !== $sku;

		$row['sku']     = $cleaned;
		$row['message'] = self::to_utf8( isset( $row['message'] ) ? (string) $row['message'] : '' );

		if ( isset( $row['status'] ) && 'staged' === $row['status'] && ( ! $valid || $too_big ) ) {
			$row['status']     = 'failed';
			$row['reason']     = 'invalid_sku';
			$row['new_values'] = array();
			$row['message']    = $valid
				? sprintf(
					/* translators: %d: maximum SKU length in characters. */
					__( 'The SKU is longer than %d characters, so it cannot be matched to a product reliably.', 'woo-stock-sync' ),
					self::SKU_MAX_LENGTH
				)
				: __( 'The SKU contains characters that are not valid UTF-8. Save the feed as UTF-8 (in Excel: "CSV UTF-8") and fetch it again.', 'woo-stock-sync' );
		}

		return $row;
	}

	/**
	 * Whether a string is valid UTF-8.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function is_utf8( $value ) {
		return 1 === preg_match( '//u', $value );
	}

	/**
	 * Return a string as valid UTF-8, replacing invalid byte sequences with U+FFFD.
	 *
	 * Uses htmlspecialchars()'s ENT_SUBSTITUTE round trip, which is core PHP (no mbstring/iconv).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function to_utf8( $value ) {
		if ( self::is_utf8( $value ) ) {
			return $value;
		}

		return htmlspecialchars_decode( htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_QUOTES );
	}

	/**
	 * Cut a valid UTF-8 string to at most $max characters, never inside a character.
	 *
	 * @param string $value Valid UTF-8 string.
	 * @param int    $max   Maximum length in characters.
	 * @return string
	 */
	private static function truncate_chars( $value, $max ) {
		if ( strlen( $value ) <= $max ) {
			return $value; // At most $max bytes is at most $max characters.
		}

		return preg_match( '/^.{0,' . (int) $max . '}/us', $value, $match ) ? $match[0] : '';
	}

	/**
	 * Insert a chunk of staged rows in a single query.
	 *
	 * @param int   $run_id Run ID.
	 * @param array $rows   Rows prepared by {@see WSS_Runner::prepare_staged_row()}.
	 * @return bool Whether the chunk was stored.
	 */
	private function insert_rows( $run_id, array $rows ) {
		if ( empty( $rows ) ) {
			return true;
		}

		global $wpdb;

		$now          = current_time( 'mysql', true );
		$values       = array();
		$placeholders = array();

		foreach ( $rows as $row ) {
			$placeholders[] = '(%d, %d, %s, %s, %s, %s, %s, %s)';
			$values[]       = (int) $run_id;
			$values[]       = (int) $row['row_num'];
			$values[]       = (string) $row['sku'];
			$values[]       = wp_json_encode( $row['new_values'] );
			$values[]       = $row['status'];
			$values[]       = $row['reason'];
			$values[]       = $row['message'];
			$values[]       = $now;
		}

		$sql = "INSERT INTO {$wpdb->prefix}wss_rows (run_id, row_num, sku, new_values, status, reason, message, updated_at) VALUES " . implode( ', ', $placeholders );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders come from a fixed template; every value is bound through prepare().
		$result = $wpdb->query( $wpdb->prepare( $sql, $values ) );

		if ( false === $result ) {
			wss_log(
				'Failed to insert staged rows.',
				array(
					'run_id'   => (int) $run_id,
					'rows'     => count( $rows ),
					'db_error' => $wpdb->last_error,
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Delete all rows staged for a run (used when a run fails during staging).
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	private function delete_rows( $run_id ) {
		global $wpdb;

		$wpdb->delete( $wpdb->prefix . 'wss_rows', array( 'run_id' => (int) $run_id ), array( '%d' ) );
	}
}
