<?php
/** Indexed attachment paths and durable, run-scoped migration work. */
if ( ! defined( 'ABSPATH' ) ) exit;

class ISXM_Migration_Store {
    const VERSION_OPTION = 'isxs_migration_schema';

    /** Replaced mappings logged in this request (capped to keep the log readable). */
    private static $replaced = 0;

    public static function table( $kind ) {
        global $wpdb;
        return $wpdb->prefix . ( $kind === 'paths' ? 'isxs_migration_paths' : 'isxs_migration_work' );
    }

    public static function install() {
        if ( (int) get_option( self::VERSION_OPTION ) === 1 ) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $paths = self::table( 'paths' ); $work = self::table( 'work' );
        $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$paths} (
            attachment_id bigint(20) unsigned NOT NULL,
            path_hash char(64) NOT NULL,
            path longtext NOT NULL,
            PRIMARY KEY  (attachment_id),
            KEY path_lookup (path_hash,attachment_id)
        ) {$charset};" );
        dbDelta( "CREATE TABLE {$work} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            run_id varchar(64) NOT NULL,
            kind varchar(12) NOT NULL,
            item_hash char(64) NOT NULL,
            payload longtext NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY identity (run_id,kind,item_hash),
            KEY pending (run_id,kind,id)
        ) {$charset};" );
        foreach ( [ $paths, $work ] as $table ) {
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
                throw new RuntimeException( 'Could not create migration tables. Check database CREATE privileges.' );
            }
        }
        update_option( self::VERSION_OPTION, 1, false );
    }

    /** Cron hook that drops work rows no live migration run needs. */
    const PURGE_HOOK = 'isxs_migration_purge';

    /** Rows deleted per statement: small enough to keep row locks short. */
    const PURGE_CHUNK = 5000;

    /**
     * Queue a purge. Off the request that triggered it: a run leaves
     * hundreds of thousands of rows, far too many for a UI click to wait on.
     */
    public static function schedule_purge() {
        if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
            wp_schedule_single_event( time() + 60, self::PURGE_HOOK );
        }
    }

    /**
     * Delete every work row except those of the migrate run that may still
     * resume (running, paused or errored). Every Migrate start used to leave
     * its whole run behind for good — millions of rows that every later
     * run's lookups had to wade through.
     *
     * The run to keep is re-read right before each DELETE, so a run started
     * while this purge is going never loses its rows: those rows can only be
     * written after its job record exists, and the ids being deleted were
     * selected before that re-read.
     *
     * @param int $budget Seconds to spend before handing over to the next cron.
     * @return bool True when nothing is left to purge.
     */
    public static function purge( $budget = 20 ) {
        $step = self::purge_step( $budget );
        if ( ! $step['done'] ) self::schedule_purge();
        return $step['done'];
    }

    /**
     * One budgeted slice of purge(), reporting how many rows it removed so
     * the admin button can show a percentage. Never schedules anything.
     *
     * @param int $budget Seconds.
     * @return array{done:bool,deleted:int}
     */
    public static function purge_step( $budget = 5 ) {
        global $wpdb;
        if ( (int) get_option( self::VERSION_OPTION ) !== 1 ) return [ 'done' => true, 'deleted' => 0 ];
        $table    = self::table( 'work' );
        $deadline = microtime( true ) + (int) $budget;
        $after    = 0;
        $deleted  = 0;
        do {
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE run_id <> %s AND id > %d ORDER BY id LIMIT %d",
                self::live_run(), $after, self::PURGE_CHUNK
            ) );
            if ( $wpdb->last_error ) break;
            if ( ! $ids ) return [ 'done' => true, 'deleted' => $deleted ];
            $after = (int) end( $ids );
            $gone  = $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$table} WHERE run_id <> %s AND id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL -- ids cast to int
                self::live_run()
            ) );
            if ( $wpdb->last_error ) break;
            $deleted += (int) $gone;
        } while ( microtime( true ) < $deadline );
        return [ 'done' => false, 'deleted' => $deleted ];
    }

    /**
     * Rows a clear will remove: the table's estimated size minus the rows
     * of the run that is kept. Counted once per clear, not per step —
     * COUNT(*) over millions of rows is the slow query being avoided.
     */
    public static function clear_target() {
        global $wpdb;
        $live = self::live_run();
        $kept = $live === '' ? 0 : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table( 'work' ) . ' WHERE run_id = %s', $live ) );
        return max( 0, self::stats()['rows'] - $kept );
    }

    /**
     * Size of the work table for the admin card. information_schema's
     * estimate, not COUNT(*): counting millions of rows on every page load
     * of the settings screen would itself be the slow query.
     *
     * @return array{rows:int,bytes:int}
     */
    public static function stats() {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT TABLE_ROWS AS n, DATA_LENGTH + INDEX_LENGTH AS b FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            self::table( 'work' )
        ) );
        return [ 'rows' => $row ? (int) $row->n : 0, 'bytes' => $row ? (int) $row->b : 0 ];
    }

    /**
     * The admin's "Clear old migration data" button. With no run that may
     * resume, the whole table goes in one TRUNCATE — seconds, and the disk
     * space comes back at once, where row-by-row DELETE of millions of rows
     * loads the database for half an hour. Otherwise only the other runs'
     * rows go, one 5-second step per call: the button calls again until
     * `done` and shows deleted/target as a percentage (`target` comes with
     * the first, $start, call only).
     *
     * The caller holds the start lock, so no run can begin between the
     * live-run check and the TRUNCATE.
     *
     * @param bool $start First call of a clear (adds `target`).
     * @return array{mode:string,done:bool,deleted:int,target?:int,rows:int,bytes:int}
     */
    public static function clear_now( $start = true ) {
        global $wpdb;
        if ( (int) get_option( self::VERSION_OPTION ) !== 1 ) {
            return [ 'mode' => 'none', 'done' => true, 'deleted' => 0, 'target' => 0 ] + self::stats();
        }
        if ( self::live_run() === '' ) {
            $target = self::stats()['rows'];
            self::check( $wpdb->query( 'TRUNCATE TABLE ' . self::table( 'work' ) ) );
            wp_clear_scheduled_hook( self::PURGE_HOOK );
            return [ 'mode' => 'truncate', 'done' => true, 'deleted' => $target, 'target' => $target ] + self::stats();
        }
        $target = $start ? self::clear_target() : null;
        $step   = self::purge_step( 5 );
        // Closing the tab mid-way must not strand the rest: cron carries on.
        if ( ! $step['done'] ) self::schedule_purge();
        $out = [ 'mode' => 'chunked' ] + $step;
        if ( $target !== null ) $out['target'] = $target;
        return $out + self::stats();
    }

    /**
     * "≈ 4,973,351 rows · 2.8 GB" for the admin card and the clear response.
     *
     * @param array{rows:int,bytes:int} $stats
     */
    public static function size_label( array $stats ) {
        // An empty InnoDB table still reports a few 16 KB pages (one per
        // index) — showing "0 rows · 48 KB" read as if something was left.
        if ( (int) $stats['rows'] === 0 ) {
            return __( 'Empty — no leftover migration data', 'cargo' );
        }
        /* translators: 1: approximate row count, 2: table size */
        return sprintf( __( '≈ %1$s rows · %2$s', 'cargo' ), number_format_i18n( $stats['rows'] ), size_format( $stats['bytes'], 1 ) ?: '0 B' );
    }

    /** The kinds of work row a run writes, in the order the details table shows them. */
    const KINDS = [ 'url', 'replay', 'guid', 'cleanup' ];

    /**
     * Row counts per run and kind for the "View details" panel. One GROUP BY
     * the `pending` (run_id,kind,id) index answers on its own — still a few
     * seconds over millions of rows, so it only runs when asked for.
     *
     * @return array<int,array{run_id:string,started:int,live:bool,counts:array<string,int>,total:int}>
     */
    public static function breakdown() {
        global $wpdb;
        if ( (int) get_option( self::VERSION_OPTION ) !== 1 ) return [];
        $rows = self::check( $wpdb->get_results( 'SELECT run_id, kind, COUNT(*) AS n FROM ' . self::table( 'work' ) . ' GROUP BY run_id, kind' ) );
        $live = self::live_run();
        $runs = [];
        foreach ( $rows as $row ) {
            $id = (string) $row->run_id;
            if ( ! isset( $runs[ $id ] ) ) {
                $runs[ $id ] = [ 'run_id' => $id, 'started' => self::run_started( $id ), 'live' => $id === $live, 'counts' => array_fill_keys( self::KINDS, 0 ), 'total' => 0 ];
            }
            $runs[ $id ]['counts'][ (string) $row->kind ] = (int) $row->n;
            $runs[ $id ]['total'] += (int) $row->n;
        }
        usort( $runs, function ( $a, $b ) { return $b['started'] <=> $a['started']; } );
        return $runs;
    }

    /**
     * When a run began, read back from its id ('r' + base36 time() + 8
     * random characters — see ISXM_Job::start()). 0 when the id has another shape.
     */
    public static function run_started( $run_id ) {
        return preg_match( '/^r([0-9a-z]+)[0-9a-zA-Z]{8}$/', (string) $run_id, $m ) ? (int) base_convert( $m[1], 36, 10 ) : 0;
    }

    /**
     * A page of one run's rows of one kind, decoded for display.
     *
     * @param string $run
     * @param string $kind  One of KINDS.
     * @param int    $after Last id already shown.
     * @param int    $limit
     * @return array{items:array,next_after:int,more:bool}
     */
    public static function sample( $run, $kind, $after = 0, $limit = 20 ) {
        if ( ! in_array( $kind, self::KINDS, true ) ) {
            throw new InvalidArgumentException( 'Unknown migration work kind.' );
        }
        $rows  = self::rows( (string) $run, $kind, (int) $after, (int) $limit + 1 );
        $more  = count( $rows ) > $limit;
        $rows  = array_slice( $rows, 0, $limit );
        $items = [];
        foreach ( $rows as $row ) {
            $data = json_decode( (string) $row->payload, true );
            $data = is_array( $data ) ? $data : [];
            $item = [ 'id' => (int) $row->id ];
            if ( $kind === 'url' ) {
                $item += [ 'old' => (string) ( $data['old'] ?? '' ), 'new' => (string) ( $data['new'] ?? '' ) ];
            } elseif ( $kind === 'replay' ) {
                $item['url'] = (string) ( $data['new'] ?? '' );
            } elseif ( $kind === 'guid' ) {
                $aid = (int) ( $data['id'] ?? 0 );
                $item['attachment'] = [ 'id' => $aid, 'title' => $aid ? (string) get_the_title( $aid ) : '', 'edit' => $aid ? (string) get_edit_post_link( $aid, 'raw' ) : '' ];
            } else {
                $path = (string) ( $data['path'] ?? '' );
                $root = wp_normalize_path( ABSPATH );
                $show = strpos( wp_normalize_path( $path ), $root ) === 0 ? substr( wp_normalize_path( $path ), strlen( $root ) ) : $path;
                $item += [ 'path' => $show, 'exists' => $path !== '' && is_file( $path ) ];
            }
            $items[] = $item;
        }
        return [ 'items' => $items, 'next_after' => $rows ? (int) end( $rows )->id : (int) $after, 'more' => $more ];
    }

    /** Whether a migrate run that may still resume exists (its rows are kept). */
    public static function has_live_run() {
        return self::live_run() !== '';
    }

    /** run_id of the migrate run that may still resume, '' when none. */
    private static function live_run() {
        $job = ISXM_Job::get( 'migrate' );
        return ( $job && $job->state !== ISXM_Job::STATE_DONE && $job->state !== ISXM_Job::STATE_CANCELLED ) ? (string) $job->run_id : '';
    }

    private static function check( $result ) {
        global $wpdb;
        if ( $result === false || $wpdb->last_error ) throw new RuntimeException( 'Migration ledger database operation failed; checkpoint retained.' );
        return $result;
    }

    public static function index_path( $id, $value ) {
        global $wpdb;
        $path = ISXM_Offload::normalize_relative_path( $value );
        if ( $path === null ) { self::delete_attachment( $id ); return; }
        $table = self::table( 'paths' );
        self::check( $wpdb->query( $wpdb->prepare(
            "REPLACE INTO {$table} (attachment_id,path_hash,path) VALUES (%d,%s,%s)", $id, hash( 'sha256', $path ), $path
        ) ) );
    }

    public static function delete_attachment( $id ) {
        if ( (int) get_option( self::VERSION_OPTION ) !== 1 ) return;
        global $wpdb;
        self::check( $wpdb->delete( self::table( 'paths' ), [ 'attachment_id' => $id ] ) );
    }

    public static function meta_changed( $meta_id, $id, $key, $value ) {
        if ( $key !== '_wp_attached_file' || (int) get_option( self::VERSION_OPTION ) !== 1 ) return;
        // Read the surviving value too when one of several meta rows was deleted.
        try { self::index_path( $id, get_post_meta( $id, $key, true ) ); }
        catch ( Throwable $e ) {
            delete_option( 'isxs_migration_index_ready' );
            isxm_log_error( $e->getMessage() );
        }
    }

    /** Bulk form of index_path(); later rows for the same attachment win. */
    public static function index_paths( array $rows ) {
        global $wpdb;
        $paths = [];
        foreach ( $rows as $row ) $paths[ (int) $row->post_id ] = ISXM_Offload::normalize_relative_path( $row->meta_value );
        $values = [];
        foreach ( $paths as $id => $path ) {
            if ( $path === null ) { self::delete_attachment( $id ); continue; }
            $values[] = $wpdb->prepare( '(%d,%s,%s)', $id, hash( 'sha256', $path ), $path );
        }
        $table = self::table( 'paths' );
        foreach ( array_chunk( $values, 500 ) as $chunk ) {
            self::check( $wpdb->query( "REPLACE INTO {$table} (attachment_id,path_hash,path) VALUES " . implode( ',', $chunk ) ) );
        }
    }

    public static function index_window( $after, $limit = 2000 ) {
        global $wpdb;
        // Served by core's meta_key index, whose InnoDB entries end with the
        // meta_id primary key, so the window stays ordered without a table scan.
        $rows = self::check( $wpdb->get_results( $wpdb->prepare(
            "SELECT meta_id,post_id,meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_id > %d ORDER BY meta_id LIMIT %d", $after, $limit
        ) ) );
        foreach ( $rows as $row ) $after = (int) $row->meta_id;
        return [ 'rows' => $rows, 'after' => $after, 'done' => count( $rows ) < $limit ];
    }

    public static function resolve( array $paths ) {
        if ( ! $paths ) return [];
        global $wpdb;
        $table = self::table( 'paths' );
        $hashes = array_map( function ( $p ) { return hash( 'sha256', $p ); }, $paths );
        $marks = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
        $rows = self::check( $wpdb->get_results( $wpdb->prepare(
            "SELECT attachment_id,path FROM {$table} WHERE path_hash IN ({$marks}) ORDER BY attachment_id", $hashes
        ) ) );
        $wanted = array_fill_keys( $paths, true ); $map = [];
        foreach ( $rows as $row ) {
            if ( isset( $wanted[ $row->path ] ) && ! isset( $map[ $row->path ] ) ) $map[ $row->path ] = (int) $row->attachment_id;
        }
        return $map;
    }

    /** Idempotent intent write, verified before the job checkpoint can advance. */
    public static function put( $run, $kind, $key, array $data ) {
        self::put_many( $run, $kind, [ $key => $data ] );
    }

    public static function put_many( $run, $kind, array $entries ) {
        global $wpdb;
        $table = self::table( 'work' );
        foreach ( array_chunk( $entries, 100, true ) as $chunk ) {
            $values = []; $expected = [];
            foreach ( $chunk as $key => $data ) {
                $hash = hash( 'sha256', (string) $key ); $payload = wp_json_encode( $data );
                if ( ! is_string( $payload ) ) throw new RuntimeException( 'Could not encode migration work.' );
                $expected[ $hash ] = $payload;
                $values[] = $wpdb->prepare( '(%s,%s,%s,%s)', $run, $kind, $hash, $payload );
            }
            self::check( $wpdb->query( "INSERT IGNORE INTO {$table} (run_id,kind,item_hash,payload) VALUES " . implode( ',', $values ) ) );
            $marks = implode( ',', array_fill( 0, count( $expected ), '%s' ) );
            $rows = self::check( $wpdb->get_results( $wpdb->prepare(
                "SELECT item_hash,payload FROM {$table} WHERE run_id=%s AND kind=%s AND item_hash IN ({$marks})",
                array_merge( [ $run, $kind ], array_keys( $expected ) )
            ) ) );
            foreach ( $rows as $row ) {
                if ( $row->payload !== $expected[ $row->item_hash ] ) {
                    // The newest intent wins: a URL that now maps elsewhere
                    // follows the record as it is now, and a cleanup hash
                    // follows the file now on disk (re-checked before any
                    // delete). Throwing here stopped the whole run on the same
                    // item at every resume.
                    $written = $wpdb->update( $table, [ 'payload' => $expected[ $row->item_hash ] ], [ 'run_id' => $run, 'kind' => $kind, 'item_hash' => $row->item_hash ] );
                    if ( $written === false ) throw new RuntimeException( 'Migration intent write failed; checkpoint retained.' );
                    if ( self::$replaced++ < 20 ) {
                        isxm_log_error( sprintf( 'Migration mapping replaced (kind=%s): was %s, now %s', $kind, mb_substr( $row->payload, 0, 300 ), mb_substr( $expected[ $row->item_hash ], 0, 300 ) ) );
                    }
                }
                unset( $expected[ $row->item_hash ] );
            }
            if ( $expected ) throw new RuntimeException( 'Migration intent write failed; checkpoint retained.' );
        }
    }

    /** Work rows of one kind, optionally only those up to an id (already handled). */
    public static function count( $run, $kind, $upto = null ) {
        global $wpdb;
        $table = self::table( 'work' );
        $sql = $upto === null
            ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE run_id=%s AND kind=%s", $run, $kind )
            : $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE run_id=%s AND kind=%s AND id<=%d", $run, $kind, $upto );
        $n = $wpdb->get_var( $sql );
        if ( $wpdb->last_error ) throw new RuntimeException( 'Migration ledger database operation failed; checkpoint retained.' );
        return (int) $n;
    }

    public static function rows( $run, $kind, $after = 0, $limit = 100 ) {
        global $wpdb;
        $table = self::table( 'work' );
        return self::check( $wpdb->get_results( $wpdb->prepare(
            "SELECT id,payload FROM {$table} WHERE run_id=%s AND kind=%s AND id>%d ORDER BY id LIMIT %d", $run, $kind, $after, $limit
        ) ) );
    }

    /** Per-row URL lookup. The full run's map never enters PHP memory. */
    public static function url_map( $run, $content ) {
        global $wpdb;
        $decoded = str_replace( '\\/', '/', $content );
        $decoded = preg_replace_callback( '/\\\\u[0-9a-fA-F]{4}(?:\\\\u[0-9a-fA-F]{4})?/', function ( $m ) {
            $v = json_decode( '"' . $m[0] . '"' ); return is_string( $v ) ? $v : $m[0];
        }, $decoded );
        preg_match_all( '~https?://(?:(?!https?://)[^"\'<>\\\\\r\n])+~u', $decoded, $matches );
        $candidates = [];
        foreach ( $matches[0] as $url ) {
            // Keep spaces and parentheses inside filenames. Try delimiter
            // boundaries as well as the full token; exact hash/path matching
            // disambiguates prose, query strings, CSS and srcset separators.
            $candidates[ $url ] = true;
            preg_match_all( '/[\s?#),;\]}]/u', $url, $ends, PREG_OFFSET_CAPTURE );
            foreach ( $ends[0] as $end ) $candidates[ substr( $url, 0, $end[1] ) ] = true;
        }
        $map = []; $table = self::table( 'work' );
        foreach ( array_chunk( array_keys( $candidates ), 100 ) as $chunk ) {
            $hashes = array_map( function ( $url ) { return hash( 'sha256', $url ); }, $chunk );
            $marks = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
            $rows = self::check( $wpdb->get_results( $wpdb->prepare(
                "SELECT payload FROM {$table} WHERE run_id=%s AND kind IN ('url','replay') AND item_hash IN ({$marks})", array_merge( [ $run ], $hashes )
            ) ) );
            foreach ( $rows as $row ) {
                $pair = json_decode( $row->payload, true );
                if ( ! isset( $candidates[ $pair['old'] ] ) ) continue;
                foreach ( ISXM_Offload::with_escaped_pairs( [ $pair ] ) as $p ) $map[ $p['old'] ] = $p['new'];
                $encoded = substr( wp_json_encode( $pair['old'] ), 1, -1 );
                $map[ $encoded ] = substr( wp_json_encode( $pair['new'] ), 1, -1 );
            }
        }
        uksort( $map, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
        return $map;
    }
}
