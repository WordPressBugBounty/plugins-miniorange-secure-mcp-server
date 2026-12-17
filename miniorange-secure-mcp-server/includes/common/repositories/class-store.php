<?php
/**
 * Persistence layer for the OAuth server (clients, codes, tokens).
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Services\OAuth\Tokens;

/**
 * Class Store
 *
 * Owns the three custom database tables used by the OAuth server and provides
 * a small typed CRUD surface over them. The schema lifecycle (create/upgrade/
 * drop) lives in {@see \MoSMCP\Common\Migration\Migration}. Secrets and tokens
 * are only ever stored here in hashed form; see
 * {@see \MoSMCP\Common\Services\OAuth\Tokens}.
 */
class Store {

	/**
	 * Hosts that identify the miniOrange gateway as the registering party.
	 *
	 * An allow-list rather than one constant so a staging gateway can be added
	 * without touching connection_source().
	 */
	const GATEWAY_HOSTS = array( 'gateway.miniorange.ai' );

	/**
	 * The gateway's default MCP server URL. Read it through gateway_mcp_url().
	 */
	const GATEWAY_MCP_URL = 'https://gateway.miniorange.ai/v2/mcp';

	/**
	 * Gateway callback paths, one per gateway flow that is sent an authorization code.
	 */
	const GATEWAY_CALLBACK_PATHS = array(
		'/callback',                // An AI app connecting through the gateway.
		'/v3/sites/claim/callback', // A site being linked from the gateway console.
	);

	/**
	 * Values returned by connection_source().
	 */
	const SOURCE_GATEWAY = 'gateway';
	const SOURCE_DIRECT  = 'direct';

	/**
	 * Transient holding the cached connection_summary() result, and its lifetime.
	 *
	 * The admin bootstrap reads the summary on every plugin page load, so the join
	 * behind it is cached. Invalidated on client insert/delete; the TTL is only a
	 * backstop for a missed invalidation.
	 */
	const SUMMARY_TRANSIENT = 'mosmcp_connection_summary';
	const SUMMARY_TTL       = 300;

	/**
	 * Set once an AI app has connected, so the Dashboard's first-run guide stays away
	 * after the site's tokens expire or are revoked.
	 */
	const CONNECTED_OPTION = 'mosmcp_has_connected';

	/**
	 * The gateway MCP server URL that AI apps are given.
	 *
	 * A plan can point AI apps at another of the gateway's endpoints through the
	 * `mosmcp_gateway_mcp_url` filter. Only `https://<gateway host>/` followed by plain
	 * path characters is used; anything else falls back to the default. A prefix check,
	 * not a URL parser: parsers disagree on `@` and `\`, and the Connect page puts this
	 * URL unquoted into terminal commands.
	 *
	 * @return string
	 */
	public static function gateway_mcp_url() {
		$url = apply_filters( 'mosmcp_gateway_mcp_url', self::GATEWAY_MCP_URL );
		if ( ! is_string( $url ) ) {
			return self::GATEWAY_MCP_URL;
		}

		foreach ( self::GATEWAY_HOSTS as $host ) {
			if ( preg_match( '#^https://' . preg_quote( $host, '#' ) . '/[A-Za-z0-9._~/-]*$#D', $url ) ) {
				return $url;
			}
		}

		return self::GATEWAY_MCP_URL;
	}

	/**
	 * Returns the prefixed table name for a given short key.
	 *
	 * @param string $key One of 'clients', 'codes', 'tokens'.
	 * @return string Fully prefixed table name.
	 */
	public static function table( $key ) {
		global $wpdb;

		return $wpdb->prefix . 'mosmcp_oauth_' . $key;
	}

	/*
	 * Clients
	 */

	/**
	 * Inserts a dynamically registered client.
	 *
	 * @param array $data Column => value pairs.
	 * @return bool True on success.
	 */
	public static function insert_client( array $data ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = (bool) $wpdb->insert( self::table( 'clients' ), $data );

		delete_transient( self::SUMMARY_TRANSIENT );

		return $ok;
	}

	/**
	 * Fetches a client by its identifier.
	 *
	 * @param string $client_id The client identifier.
	 * @return array|null Client row as an associative array, or null when missing.
	 */
	public static function get_client( $client_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %s', self::table( 'clients' ), $client_id ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Redirect URIs an authorization code may be sent to: the gateway's callbacks.
	 *
	 * Registration is open (RFC 7591), so without this list anyone could register an
	 * address of their own and phish a code with a consent link. AI apps connect
	 * through the gateway only, so its callbacks are the only destinations needed.
	 *
	 * @return string[]
	 */
	public static function gateway_redirect_uris() {
		$uris = array();
		foreach ( self::GATEWAY_HOSTS as $host ) {
			foreach ( self::GATEWAY_CALLBACK_PATHS as $path ) {
				$uris[] = 'https://' . $host . $path;
			}
		}

		/**
		 * Filters the redirect URIs treated as the gateway's.
		 *
		 * Only these may be registered or sent an authorization code, and connections
		 * using them count as gateway connections. For a local or staging gateway;
		 * each entry is matched exactly.
		 *
		 * @param string[] $uris Exact redirect URIs.
		 */
		$uris = apply_filters( 'mosmcp_allowed_redirect_uris', $uris );

		return array_values( array_filter( (array) $uris, 'is_string' ) );
	}

	/**
	 * Whether a redirect URI is one of the gateway's.
	 *
	 * @param mixed $uri Redirect URI.
	 * @return bool
	 */
	public static function is_gateway_redirect_uri( $uri ) {
		return is_string( $uri ) && '' !== $uri && in_array( $uri, self::gateway_redirect_uris(), true );
	}

	/**
	 * Classifies a set of registered redirect URIs as gateway or direct.
	 *
	 * Nothing reaches the MCP endpoint without registering as an OAuth client first,
	 * and whoever registers supplies its own redirect URI: the gateway supplies a
	 * callback on its own host, while an AI client talking straight to this site
	 * supplies its own (chatgpt.com, claude.ai, a loopback for desktop apps). So the
	 * redirect URI's host already records which route was used — and since these rows
	 * are never garbage-collected, it records it for connections made long before
	 * this code shipped.
	 *
	 * Matched on the host, not the exact callback that new registrations must use
	 * (gateway_redirect_uris()), so every existing gateway connection stays one.
	 *
	 * Gateway only when EVERY URI is on a gateway host: a registration mixing a
	 * gateway callback with a foreign one is not the gateway, and accepting it as one
	 * would be a way around the stop on direct connections.
	 *
	 * Matched on the parsed host, never a substring of the stored JSON — a
	 * `LIKE '%gateway.miniorange.ai%'` would also match
	 * `https://elsewhere.example/?x=gateway.miniorange.ai`.
	 *
	 * @param string[] $redirect_uris Registered redirect URIs.
	 * @return string self::SOURCE_GATEWAY or self::SOURCE_DIRECT.
	 */
	public static function connection_source( array $redirect_uris ) {
		if ( empty( $redirect_uris ) ) {
			return self::SOURCE_DIRECT;
		}

		foreach ( $redirect_uris as $uri ) {
			if ( ! is_string( $uri ) ) {
				return self::SOURCE_DIRECT;
			}

			// So a local or staging gateway added through `mosmcp_allowed_redirect_uris`
			// counts as the gateway too.
			if ( self::is_gateway_redirect_uri( $uri ) ) {
				continue;
			}

			$host = wp_parse_url( $uri, PHP_URL_HOST );
			if ( ! is_string( $host ) || ! in_array( strtolower( $host ), self::GATEWAY_HOSTS, true ) ) {
				return self::SOURCE_DIRECT;
			}
		}

		return self::SOURCE_GATEWAY;
	}

	/**
	 * Classifies a client row by the redirect URIs stored on it.
	 *
	 * Derived on read rather than stored in a column: `redirect_uris` is already
	 * persisted and immutable for the life of the row, so a column would only
	 * duplicate it — and would need a schema change plus a backfill to say the same
	 * thing.
	 *
	 * @param array<string, mixed> $client Client row.
	 * @return string self::SOURCE_GATEWAY or self::SOURCE_DIRECT.
	 */
	public static function client_connection_source( array $client ) {
		$uris = isset( $client['redirect_uris'] ) ? json_decode( (string) $client['redirect_uris'], true ) : array();

		return self::connection_source( is_array( $uris ) ? $uris : array() );
	}

	/**
	 * Site-level gateway/direct counts, for the deprecation notice.
	 *
	 * `direct_live` counts direct clients still holding an unexpired refresh token.
	 * Refresh tokens last 14 days and only go away via rotation or client deletion,
	 * making them the closest available signal for "this connection is in active
	 * use"; access tokens expire hourly and would read as idle almost immediately.
	 *
	 * @return array{gateway:int, direct:int, direct_live:int, direct_names:string[]}
	 */
	public static function connection_summary() {
		global $wpdb;

		$cached = get_transient( self::SUMMARY_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.client_name, c.redirect_uris,
				        COUNT(t.token_hash) AS live_refresh
				 FROM %i AS c
				 LEFT JOIN %i AS t
				        ON t.client_id = c.client_id AND t.type = %s AND t.expires >= %d
				 GROUP BY c.client_id',
				self::table( 'clients' ),
				self::table( 'tokens' ),
				Tokens::TYPE_REFRESH,
				time()
			),
			ARRAY_A
		);

		$summary = array(
			'gateway'      => 0,
			'direct'       => 0,
			'direct_live'  => 0,
			'direct_names' => array(),
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( self::SOURCE_GATEWAY === self::client_connection_source( $row ) ) {
				++$summary['gateway'];
				continue;
			}

			++$summary['direct'];

			if ( (int) $row['live_refresh'] > 0 ) {
				++$summary['direct_live'];
			}

			$name = trim( (string) $row['client_name'] );
			if ( '' !== $name && ! in_array( $name, $summary['direct_names'], true ) ) {
				$summary['direct_names'][] = $name;
			}
		}

		set_transient( self::SUMMARY_TRANSIENT, $summary, self::SUMMARY_TTL );

		return $summary;
	}

	/**
	 * Returns the number of registered clients.
	 *
	 * @return int Client count.
	 */
	public static function count_clients() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table( 'clients' ) ) );
	}

	/**
	 * Returns the number of enabled clients.
	 *
	 * @return int Enabled client count.
	 */
	public static function count_enabled_clients() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_enabled = 1', self::table( 'clients' ) )
		);
	}

	/**
	 * Returns all clients with their active (non-expired access) token count.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function list_clients() {
		global $wpdb;

		$clients_table = self::table( 'clients' );
		$tokens_table  = self::table( 'tokens' );
		$now           = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.client_id, c.client_name, c.is_enabled, c.allowed_abilities, c.created,
				        COUNT(t.token_hash) AS active_token_count
				 FROM %i AS c
				 LEFT JOIN %i AS t
				        ON t.client_id = c.client_id AND t.type = %s AND t.expires >= %d
				 GROUP BY c.client_id
				 ORDER BY c.created DESC',
				$clients_table,
				$tokens_table,
				Tokens::TYPE_ACCESS,
				$now
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map(
			function ( $row ) {
				$row['is_enabled']         = (int) $row['is_enabled'];
				$row['created']            = (int) $row['created'];
				$row['active_token_count'] = (int) $row['active_token_count'];
				$row['allowed_abilities']  = null !== $row['allowed_abilities']
					? json_decode( $row['allowed_abilities'], true )
					: null;
				return $row;
			},
			$rows
		);
	}

	/**
	 * Returns each client's newest refresh-token expiry, for token-age diagnostics.
	 *
	 * @param string $exclude_prefix Client-id prefix to leave out (the connection test's own client).
	 * @return list<array{client_name:string, last_issued:int|null, refresh_expires:int|null}>
	 */
	public static function linked_client_tokens( $exclude_prefix ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.client_name, MAX(t.expires) AS refresh_expires
				 FROM %i AS c
				 LEFT JOIN %i AS t ON t.client_id = c.client_id AND t.type = %s
				 WHERE c.client_id NOT LIKE %s
				 GROUP BY c.client_id
				 ORDER BY c.created DESC
				 LIMIT 20',
				self::table( 'clients' ),
				self::table( 'tokens' ),
				Tokens::TYPE_REFRESH,
				$wpdb->esc_like( $exclude_prefix ) . '%'
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$expires = (int) $row['refresh_expires'];
			$out[]   = array(
				'client_name'     => (string) $row['client_name'],
				// Refresh tokens rotate on use, so expiry minus the fixed lifetime is when the newest one was issued.
				'last_issued'     => $expires > 0 ? $expires - Tokens::REFRESH_TTL : null,
				'refresh_expires' => $expires > 0 ? $expires : null,
			);
		}

		return $out;
	}

	/**
	 * Updates allowed fields on a client row.
	 *
	 * @param string               $client_id The client identifier.
	 * @param array<string, mixed> $data      Column => value pairs (is_enabled, client_name, allowed_abilities).
	 * @return bool True on success.
	 */
	public static function update_client( $client_id, array $data ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			self::table( 'clients' ),
			$data,
			array( 'client_id' => $client_id )
		);

		return false !== $result;
	}

	/**
	 * Deletes a client and all tokens issued for it.
	 *
	 * @param string $client_id The client identifier.
	 * @return void
	 */
	public static function delete_client( $client_id ) {
		global $wpdb;

		// Revoke all tokens first.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table( 'tokens' ), array( 'client_id' => $client_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table( 'codes' ), array( 'client_id' => $client_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table( 'clients' ), array( 'client_id' => $client_id ) );

		delete_transient( self::SUMMARY_TRANSIENT );
	}

	/**
	 * Users with a live connection: an unexpired access or refresh token whose
	 * client still exists.
	 *
	 * @param string $exclude_prefix Client-id prefix to leave out (the connection test's own client).
	 * @return list<array{user_id:int, connections:int, last_active:int}> One row per user:
	 *         how many client registrations they hold, and when their newest token was issued.
	 */
	public static function connected_users( $exclude_prefix ) {
		global $wpdb;

		// Issue time is the expiry minus the lifetime, which differs by token type.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.user_id, COUNT(DISTINCT t.client_id) AS connections,
				        MAX( t.expires - CASE WHEN t.type = %s THEN %d ELSE %d END ) AS last_active
				 FROM %i AS t INNER JOIN %i AS c ON c.client_id = t.client_id
				 WHERE t.type IN ( %s, %s ) AND t.expires >= %d AND t.client_id NOT LIKE %s
				 GROUP BY t.user_id',
				Tokens::TYPE_REFRESH,
				Tokens::REFRESH_TTL,
				Tokens::ACCESS_TTL,
				self::table( 'tokens' ),
				self::table( 'clients' ),
				Tokens::TYPE_ACCESS,
				Tokens::TYPE_REFRESH,
				time(),
				$wpdb->esc_like( $exclude_prefix ) . '%'
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'user_id'     => (int) $row['user_id'],
				'connections' => (int) $row['connections'],
				'last_active' => (int) $row['last_active'],
			);
		}

		return $out;
	}

	/**
	 * Removes every client registration, authorization code and token, so each AI
	 * app connected to the site has to connect and be approved again.
	 *
	 * Clients go first: a token or code whose client no longer exists is refused
	 * (REST_Controller::authenticate(), OAuth_Server), so one issued while this runs
	 * cannot be used either. AI Agents, settings and the logs are left alone.
	 *
	 * @return array{clients:int, codes:int, tokens:int}|false Rows removed, or false
	 *                                                         when a delete failed.
	 */
	public static function revoke_all() {
		global $wpdb;

		// Run for its side effect: it records CONNECTED_OPTION from the refresh tokens about
		// to be deleted, so the Dashboard does not fall back to the first-run guide.
		self::has_ever_issued_token();

		$removed = array();
		foreach ( array( 'clients', 'codes', 'tokens' ) as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table( $key ) ) );
			if ( false === $result ) {
				delete_transient( self::SUMMARY_TRANSIENT );
				return false;
			}
			$removed[ $key ] = (int) $result;
		}

		delete_transient( self::SUMMARY_TRANSIENT );

		return $removed;
	}

	/**
	 * When the user's newest live token was issued, counted as connected_users()
	 * counts: an unexpired access or refresh token whose client still exists.
	 *
	 * @param int    $user_id        WordPress user ID.
	 * @param string $exclude_prefix Client-id prefix to leave out (the connection test's own client).
	 * @return int Issue time, or 0 when the user has no live token.
	 */
	public static function user_last_token_issued( $user_id, $exclude_prefix ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX( t.expires - CASE WHEN t.type = %s THEN %d ELSE %d END )
				 FROM %i AS t INNER JOIN %i AS c ON c.client_id = t.client_id
				 WHERE t.user_id = %d AND t.type IN ( %s, %s ) AND t.expires >= %d AND t.client_id NOT LIKE %s',
				Tokens::TYPE_REFRESH,
				Tokens::REFRESH_TTL,
				Tokens::ACCESS_TTL,
				self::table( 'tokens' ),
				self::table( 'clients' ),
				(int) $user_id,
				Tokens::TYPE_ACCESS,
				Tokens::TYPE_REFRESH,
				time(),
				$wpdb->esc_like( $exclude_prefix ) . '%'
			)
		);
	}

	/**
	 * Whether an AI app still holds a live token for a user: what revoking its connection
	 * ("Revoke" on Connections, or revoke all) takes away.
	 *
	 * @param string $client_id The AI app's client ID.
	 * @param int    $user_id   WordPress user ID.
	 * @return bool
	 */
	public static function client_has_token( $client_id, $user_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT EXISTS ( SELECT 1 FROM %i WHERE client_id = %s AND user_id = %d AND expires >= %d )',
				self::table( 'tokens' ),
				(string) $client_id,
				(int) $user_id,
				time()
			)
		);
	}

	/**
	 * Whether a user holds any token or pending authorization code.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public static function user_has_connection( $user_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT EXISTS ( SELECT 1 FROM %i WHERE user_id = %d ) OR EXISTS ( SELECT 1 FROM %i WHERE user_id = %d )',
				self::table( 'tokens' ),
				(int) $user_id,
				self::table( 'codes' ),
				(int) $user_id
			)
		);
	}

	/**
	 * Signs the given users' AI apps out: removes their tokens and authorization
	 * codes, and every client registration no one outside the set holds a token or
	 * code for.
	 *
	 * Those clients go first, since a token or code whose client is gone is refused
	 * (REST_Controller::authenticate(), OAuth_Server). A refresh that races this call
	 * fails either way: its client is gone, or issue_successor() finds its rotated
	 * marker deleted and drops the new pair. A code already being exchanged can still
	 * complete; that is the person approving a new connection, the same as
	 * reconnecting straight after. Other users' connections, AI Agents, settings and
	 * the logs are left alone.
	 *
	 * @param int[] $user_ids WordPress user IDs.
	 * @return array{clients:int, codes:int, tokens:int}|false Rows removed, or false
	 *                                                         when a delete failed.
	 */
	public static function revoke_users( array $user_ids ) {
		global $wpdb;

		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( empty( $user_ids ) ) {
			return array(
				'clients' => 0,
				'codes'   => 0,
				'tokens'  => 0,
			);
		}

		$tokens  = self::table( 'tokens' );
		$codes   = self::table( 'codes' );
		$clients = self::table( 'clients' );
		$in      = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );

		// Run for its side effect: it records CONNECTED_OPTION from the refresh tokens about
		// to be deleted, so the Dashboard does not fall back to the first-run guide.
		self::has_ever_issued_token();

		// The candidate clients are worked out once, as a derived table; an IN ( subquery )
		// here would rescan both tables for every client row.
		$sql  = "DELETE c FROM %i AS c
			INNER JOIN ( SELECT client_id FROM %i WHERE user_id IN ( {$in} ) UNION SELECT client_id FROM %i WHERE user_id IN ( {$in} ) ) AS s
				ON s.client_id = c.client_id
			WHERE NOT EXISTS ( SELECT 1 FROM %i AS t WHERE t.client_id = c.client_id AND t.user_id NOT IN ( {$in} ) )
			AND NOT EXISTS ( SELECT 1 FROM %i AS d WHERE d.client_id = c.client_id AND d.user_id NOT IN ( {$in} ) )";
		$args = array_merge( array( $clients, $tokens ), $user_ids, array( $codes ), $user_ids, array( $tokens ), $user_ids, array( $codes ), $user_ids );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$removed_clients = $wpdb->query( $wpdb->prepare( $sql, $args ) );

		$removed = array();
		$tables  = array(
			'tokens' => $tokens,
			'codes'  => $codes,
		);
		foreach ( $tables as $key => $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$removed[ $key ] = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE user_id IN ( {$in} )", array_merge( array( $table ), $user_ids ) ) );
		}

		delete_transient( self::SUMMARY_TRANSIENT );

		if ( false === $removed_clients || false === $removed['tokens'] || false === $removed['codes'] ) {
			return false;
		}

		return array(
			'clients' => (int) $removed_clients,
			'codes'   => (int) $removed['codes'],
			'tokens'  => (int) $removed['tokens'],
		);
	}

	/**
	 * Returns the number of non-expired access tokens across all clients.
	 *
	 * @return int Active token count.
	 */
	public static function count_active_tokens() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE type = %s AND expires >= %d',
				self::table( 'tokens' ),
				Tokens::TYPE_ACCESS,
				time()
			)
		);
	}

	/**
	 * Returns the number of distinct WordPress users with a non-expired access token.
	 *
	 * @return int Connected member count.
	 */
	public static function count_connected_members() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT user_id) FROM %i WHERE type = %s AND expires >= %d',
				self::table( 'tokens' ),
				Tokens::TYPE_ACCESS,
				time()
			)
		);
	}

	/**
	 * Whether any client has ever completed a token exchange.
	 *
	 * True once CONNECTED_OPTION is set: when a connection is approved, or when this
	 * finds a refresh token on a site that connected before the option existed.
	 * Tokens alone are not a lasting signal: expired ones are purged and
	 * a revoke removes the rest. Refresh tokens rather than access tokens,
	 * because access tokens last an hour and the connection test mints only those.
	 *
	 * @return bool
	 */
	public static function has_ever_issued_token() {
		global $wpdb;

		if ( get_option( self::CONNECTED_OPTION ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE type = %s',
				self::table( 'tokens' ),
				Tokens::TYPE_REFRESH
			)
		) > 0;

		if ( $found ) {
			self::mark_connected();
		}

		return $found;
	}

	/**
	 * Records that an AI app has connected (see has_ever_issued_token()).
	 *
	 * @return void
	 */
	public static function mark_connected() {
		// Not autoloaded: only the plugin's admin pages and the token exchange read it.
		add_option( self::CONNECTED_OPTION, '1', '', false );
	}

	/*
	 * Authorization codes
	 */

	/**
	 * Stores an authorization code.
	 *
	 * @param array $data Column => value pairs.
	 * @return bool True on success.
	 */
	public static function insert_code( array $data ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->insert( self::table( 'codes' ), $data );
	}

	/**
	 * Fetches an authorization code by its hash.
	 *
	 * @param string $code_hash The hashed code.
	 * @return array|null Code row as an associative array, or null when missing.
	 */
	public static function get_code( $code_hash ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE code_hash = %s', self::table( 'codes' ), $code_hash ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Spends an authorization code (codes are single-use).
	 *
	 * The delete is the check: only the request whose DELETE actually removed the row may
	 * exchange the code. Two concurrent exchanges can both read the row first, so the
	 * earlier read alone cannot stop a code being spent twice.
	 *
	 * @param string $code_hash The hashed code.
	 * @return bool True when this call removed the code, false if it was already spent.
	 */
	public static function claim_code( $code_hash ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( self::table( 'codes' ), array( 'code_hash' => $code_hash ) );

		return false !== $deleted && $deleted > 0;
	}

	/*
	 * Tokens
	 */

	/**
	 * Stores an access or refresh token.
	 *
	 * @param array $data Column => value pairs.
	 * @return bool True on success.
	 */
	public static function insert_token( array $data ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->insert( self::table( 'tokens' ), $data );
	}

	/**
	 * Fetches a token by its hash.
	 *
	 * @param string $token_hash The hashed token.
	 * @return array|null Token row as an associative array, or null when missing.
	 */
	public static function get_token( $token_hash ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s', self::table( 'tokens' ), $token_hash ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Deletes a token by its hash.
	 *
	 * @param string $token_hash The hashed token.
	 * @return void
	 */
	public static function delete_token( $token_hash ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table( 'tokens' ), array( 'token_hash' => $token_hash ) );
	}

	/**
	 * Spends a refresh token (refresh tokens are single-use and rotate).
	 *
	 * The delete is the check: only the request whose DELETE actually removed the row may
	 * issue a new pair. Two concurrent refreshes can both read the row first, so the earlier
	 * read alone cannot stop a refresh token being spent twice.
	 *
	 * @param string $token_hash The hashed refresh token.
	 * @return bool True when this call removed the token, false if it was already spent.
	 */
	public static function claim_token( $token_hash ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( self::table( 'tokens' ), array( 'token_hash' => $token_hash ) );

		return false !== $deleted && $deleted > 0;
	}

	/**
	 * Deletes all tokens descended from a given refresh token.
	 *
	 * @param string $parent_hash The hashed refresh token whose children to remove.
	 * @return void
	 */
	public static function delete_tokens_by_parent( $parent_hash ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table( 'tokens' ), array( 'parent_hash' => $parent_hash ) );
	}

	/**
	 * Removes expired codes and tokens.
	 *
	 * @return void
	 */
	public static function purge_expired() {
		global $wpdb;

		$now = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires < %d', self::table( 'codes' ), $now ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires < %d', self::table( 'tokens' ), $now ) );
	}
}
