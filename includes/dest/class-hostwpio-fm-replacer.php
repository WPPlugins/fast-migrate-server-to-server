<?php
/**
 * Serialization-safe search & replace over the imported temp tables.
 *
 * Builds a replacement map of source→destination URL/path variants
 * (plain, scheme variants, JSON-escaped, URL-encoded) and walks every
 * text column with keyset/offset pagination under the tick budget.
 *
 * @package FastMigrationServerToServer
 */

if (!defined('ABSPATH')) {
        exit;
}

class HostWPIO_FM_Replacer
{

        const PAGE = 2500;

        /**
         * Batch size for multi-row UPDATE statements.
         * Groups N row updates into a single CASE WHEN SQL statement,
         * reducing round-trips on slow MySQL (Cloudways, shared hosting).
         */
        const BATCH_SIZE = 100;

        /**
         * Build the ordered (longest-first) replacement map.
         *
         * @param array $source_env Manifest source env.
         * @return array search => replace.
         */
        public static function build_map($source_env, $dest_url = null)
        {
                $pairs = array();

                $src_home = untrailingslashit($source_env['home']);
                $dst_home = null !== $dest_url ? untrailingslashit($dest_url) : untrailingslashit(home_url());
                $src_site = untrailingslashit($source_env['siteurl']);
                $dst_site = null !== $dest_url ? untrailingslashit($dest_url) : untrailingslashit(site_url());

                foreach (array(array($src_home, $dst_home), array($src_site, $dst_site)) as $pair) {
                        list($from, $to) = $pair;
                        if ($from === $to || !$from) {
                                continue;
                        }
                        $from_host = preg_replace('#^https?://#i', '', $from);
                        $to_host = preg_replace('#^https?://#i', '', $to);

                        // Scheme variants.
                        // Cover the www-flipped variant of the source host too: content
                        // frequently links the "other" form, and after migration those
                        // links must not keep pointing at the old site.
                        $from_hosts = array($from_host);
                        if (0 === stripos($from_host, 'www.')) {
                                $from_hosts[] = substr($from_host, 4);
                        } else {
                                $from_hosts[] = 'www.' . $from_host;
                        }

                        foreach ($from_hosts as $fh) {
                                $pairs['https://' . $fh] = preg_match('#^https://#i', $to) ? $to : 'http://' . $to_host;
                                $pairs['http://' . $fh] = $to;
                                $pairs['//' . $fh] = '//' . $to_host;
                                // Bare-host only when hosts differ (avoid clobbering paths when
                                // only the scheme changed). Applied CONTEXT-AWARE in apply_map:
                                // never inside email addresses or other (sub)domains.
                                if (strtolower($fh) !== strtolower($to_host)) {
                                        $pairs[$fh] = $to_host;
                                }
                        }
                }

                // Filesystem paths.
                if (!empty($source_env['abspath']) && untrailingslashit($source_env['abspath']) !== untrailingslashit(HostWPIO_FM_Helpers::site_root())) {
                        $pairs[untrailingslashit($source_env['abspath'])] = untrailingslashit(HostWPIO_FM_Helpers::site_root());
                }
                if (!empty($source_env['content']) && untrailingslashit($source_env['content']) !== untrailingslashit(HostWPIO_FM_Helpers::content_dir())) {
                        $pairs[untrailingslashit($source_env['content'])] = untrailingslashit(HostWPIO_FM_Helpers::content_dir());
                }

                // Expand with JSON-escaped and URL-encoded variants.
                $map = array();
                foreach ($pairs as $from => $to) {
                        $map[$from] = $to;
                        $json_from = str_replace('/', '\\/', $from);
                        $json_to = str_replace('/', '\\/', $to);
                        if ($json_from !== $from) {
                                $map[$json_from] = $json_to;
                        }
                        $url_from = rawurlencode($from);
                        $url_to = rawurlencode($to);
                        if ($url_from !== $from) {
                                $map[$url_from] = $url_to;
                        }
                }

                // Longest first so subset strings don't pre-empt.
                uksort(
                        $map,
                        function ($a, $b) {
                                return strlen($b) - strlen($a);
                        }
                );

                return apply_filters('hostwpio_fm_replace_map', $map, $source_env);
        }

        /**
         * Run a replace slice within the budget.
         *
         * Cursor: {
         *   tables: string[] (temp tables, set on first call),
         *   table_index: int, pk: string|null, last_pk: mixed, offset: int,
         *   cols: array|null, replaced: int
         * }
         *
         * @param array         $cursor   Cursor.
         * @param array         $map      Replacement map.
         * @param array|null    $tables   Optional explicit table list (defaults to
         *                                the imported temp tables). Used by the
         *                                "Take this website live" flow, which walks
         *                                the LIVE, already-swapped tables instead.
         * @param callable|null $skip_row Optional callback fn( $table, $row ): bool —
         *                                return true to leave a row untouched. Used to
         *                                protect siteurl/home from being rewritten
         *                                mid-run (they flip LAST, see Go_Live).
         * @return array { cursor, complete: bool, replaced: int, error: string|null }
         */
        public static function replace_tick( $cursor, $map, $tables = null, $skip_row = null )
        {
                global $wpdb;

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'tables' => null !== $tables ? array_values( (array) $tables ) : HostWPIO_FM_Db_Importer::temp_tables(),
                                'table_index' => 0,
                                'pk' => null,
                                'last_pk' => null,
                                'offset' => 0,
                                'cols' => null,
                                'replaced' => 0,
                        );
                }

                if (empty($map)) {
                        return array(
                                'cursor' => $cursor,
                                'complete' => true,
                                'replaced' => 0,
                                'error' => null,
                        );
                }

                $search = array_keys($map);

                // SQL pre-filter: let MySQL discard rows with no possible hit before
                // they ever reach PHP. We filter on the SHORT distinctive needles
                // (hosts/paths) — a superset of all variant hits, since every variant
                // contains one of these as a substring... except JSON/URL-encoded
                // forms, which we add explicitly.
                $needles = array();
                foreach ($search as $s) {
                        $needles[] = $s;
                }
                $needles = array_values(array_unique($needles));

                while ($cursor['table_index'] < count($cursor['tables']) && HostWPIO_FM_Helpers::have_time(1.0)) {
                        // Table name is a real schema identifier (from
                        // HostWPIO_FM_Db_Importer::temp_tables(), itself sourced from
                        // SHOW TABLES LIKE) — never user input. Passed through
                        // wpdb::prepare()'s %i placeholder below rather than manual
                        // backtick-escaping.
                        $table = $cursor['tables'][$cursor['table_index']];

                        // Discover columns once per table.
                        if (null === $cursor['cols']) {
                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- identifier is %i-prepared below; read-only introspection on temp migration tables.
                                $columns = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $table), ARRAY_A);
                                $text = array();
                                $pk = null;
                                foreach ($columns as $col) {
                                        if ('PRI' === $col['Key'] && null === $pk) {
                                                $pk = (false === strpos((string) $col['Type'], 'char') && false === strpos((string) $col['Type'], 'text')) ? $col['Field'] : $pk;
                                        }
                                        if (
                                                preg_match('/char|text|blob|json/i', $col['Type'])
                                                && !self::is_protected_column($table, $col['Field'])
                                        ) {
                                                $text[] = $col['Field'];
                                        }
                                }
                                // Composite-PK detection: if >1 PRI col, fall back to offset paging.
                                $pri_count = 0;
                                foreach ($columns as $col) {
                                        if ('PRI' === $col['Key']) {
                                                $pri_count++;
                                        }
                                }
                                if ($pri_count > 1) {
                                        $pk = null;
                                }
                                $cursor['pk'] = $pk;
                                $cursor['cols'] = $text;
                                $cursor['last_pk'] = null;
                                $cursor['offset'] = 0;
                        }

                        // Nothing replaceable in this table?
                        if (empty($cursor['cols'])) {
                                $cursor['table_index']++;
                                $cursor['cols'] = null;
                                continue;
                        }

                        $pk = $cursor['pk'];

                        // Every identifier below (columns, table, PK, ORDER BY target)
                        // is passed as a %i wpdb::prepare() placeholder argument — never
                        // interpolated into the SQL string directly. %i requires WP 6.2+
                        // (this plugin's minimum), see wpdb::prepare() since 6.2.0.
                        $select_cols = $cursor['cols'];
                        if ($pk) {
                                array_unshift($select_cols, $pk);
                        }
                        $select_placeholders = implode(', ', array_fill(0, count($select_cols), '%i'));

                        $done_table = false;

                        while (HostWPIO_FM_Helpers::have_time(1.0)) {
                                if ($pk) {
                                        $sql = "SELECT {$select_placeholders} FROM %i WHERE ";
                                        $args = $select_cols;
                                        $args[] = $table;
                                        if (null === $cursor['last_pk']) {
                                                $sql .= '1=1';
                                        } else {
                                                $sql .= '%i > %s';
                                                $args[] = $pk;
                                                $args[] = $cursor['last_pk'];
                                        }

                                        // SQL pre-filter (keyset path only — OFFSET pagination would
                                        // shift as updates remove matches): MySQL discards
                                        // non-matching rows before they reach PHP. Typically skips
                                        // 95%+ of a table. Every column name and search value is a
                                        // %i / %s placeholder argument — never interpolated. Args are
                                        // only merged into $args if the clause is actually appended to
                                        // $sql below, so the argument COUNT always matches the
                                        // placeholder COUNT in the final query string.
                                        $like_parts = array();
                                        $like_args = array();
                                        foreach ($cursor['cols'] as $col) {
                                                foreach ($needles as $needle) {
                                                        $like_parts[] = '%i LIKE %s';
                                                        $like_args[] = $col;
                                                        $like_args[] = '%' . $wpdb->esc_like($needle) . '%';
                                                }
                                        }
                                        if ($like_parts && count($like_parts) <= 60) { // Sanity cap on clause size.
                                                $sql .= ' AND (' . implode(' OR ', $like_parts) . ')';
                                                $args = array_merge($args, $like_args);
                                        }

                                        $sql .= ' ORDER BY %i LIMIT %d';
                                        $args[] = $pk;
                                        $args[] = self::PAGE;

                                        // $sql and $args are built together above, one
                                        // placeholder token paired with exactly one $args
                                        // entry at every step (column list, table, WHERE,
                                        // LIKE filter, ORDER BY, LIMIT) — the static
                                        // "expected N replacements" checker cannot trace a
                                        // placeholder COUNT that is only known at runtime
                                        // (it varies with the number of text columns and
                                        // search needles in this table), so it undercounts;
                                        // $args is a plain array of scalars (column/table/pk
                                        // names, search values, page size), never raw SQL
                                        // text, and is not interpolated into $sql anywhere
                                        // above — every value in it becomes a %i/%s/%d
                                        // wpdb::prepare() argument.
                                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the static checker cannot see the %i/%s/%d tokens because they exist only inside the $sql variable at runtime, not literally in the query string argument it scans (see comment above).
                                        $rows = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
                                } else {
                                        $args = $select_cols;
                                        $args[] = $table;
                                        $args[] = self::PAGE;
                                        $args[] = (int) $cursor['offset'];
                                        // $select_placeholders holds ONLY the literal string
                                        // "%i, %i, ..." (one %i per column in $select_cols,
                                        // built earlier in this method from the column
                                        // COUNT, never from any column name); $args supplies
                                        // the actual column/table names and integers as
                                        // normal wpdb::prepare() placeholder arguments.
                                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the static checker cannot count the %i tokens hidden inside $select_placeholders at runtime.
                                        $rows = $wpdb->get_results($wpdb->prepare("SELECT {$select_placeholders} FROM %i LIMIT %d OFFSET %d", $args), ARRAY_A);
                                }

                                if (empty($rows)) {
                                        $done_table = true;
                                        break;
                                }

                                // Collect updates for batched execution (major speedup on slow MySQL).
                                $batch_updates = array(); // For PK tables: { pk_val => { col => new_val } }
                                $nopk_updates = array(); // For no-PK tables: fall back to individual updates.

                                foreach ($rows as $row) {
                                        // Optional row-level opt-out (used by Go Live to
                                        // protect siteurl/home; see the method docblock).
                                        if (is_callable($skip_row) && $skip_row($table, $row)) {
                                                continue;
                                        }
                                        $updates = array();
                                        foreach ($cursor['cols'] as $col) {
                                                $value = isset($row[$col]) ? $row[$col] : null;
                                                if (null === $value || '' === $value || is_numeric($value)) {
                                                        continue;
                                                }
                                                // Quick reject: no search hit at all.
                                                $hit = false;
                                                foreach ($search as $s) {
                                                        if (false !== strpos($value, $s)) {
                                                                $hit = true;
                                                                break;
                                                        }
                                                }
                                                if (!$hit) {
                                                        continue;
                                                }
                                                $new = self::replace_value($value, $map);
                                                if ($new !== $value) {
                                                        $updates[$col] = $new;
                                                }
                                        }

                                        if ($updates && $pk && isset($row[$pk])) {
                                                // Queue for batched UPDATE.
                                                $batch_updates[] = array(
                                                        'pk' => $row[$pk],
                                                        'cols' => $updates,
                                                );
                                        } elseif ($updates && !$pk) {
                                                // No PK: queue for individual update (rare).
                                                $where_orig = array();
                                                foreach ($cursor['cols'] as $col) {
                                                        if (isset($row[$col]) && null !== $row[$col] && strlen((string) $row[$col]) < 1000) {
                                                                $where_orig[$col] = $row[$col];
                                                        }
                                                }
                                                if ($where_orig) {
                                                        $nopk_updates[] = array(
                                                                'table' => $table,
                                                                'updates' => $updates,
                                                                'where' => $where_orig,
                                                        );
                                                }
                                        }
                                }

                                // Execute batched UPDATE for PK tables (1 query instead of N).
                                if (!empty($batch_updates)) {
                                        // Process in chunks to avoid oversized SQL on strict hosts.
                                        $chunks = array_chunk($batch_updates, self::BATCH_SIZE);
                                        foreach ($chunks as $chunk) {
                                                $cursor['replaced'] += self::batch_update($table, $pk, $chunk);
                                        }
                                }

                                // Execute individual updates for no-PK tables (fallback path).
                                foreach ($nopk_updates as $nopk) {
                                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                                        $wpdb->update($nopk['table'], $nopk['updates'], $nopk['where']);
                                        $cursor['replaced'] += count($nopk['updates']);
                                }

                                if ($pk) {
                                        $last = end($rows);
                                        $cursor['last_pk'] = $last[$pk];
                                } else {
                                        $cursor['offset'] += count($rows);
                                }

                                if (count($rows) < self::PAGE) {
                                        $done_table = true;
                                        break;
                                }
                        }

                        if ($done_table) {
                                $cursor['table_index']++;
                                $cursor['cols'] = null;
                        } else {
                                break;
                        }
                }

                return array(
                        'cursor' => $cursor,
                        'complete' => ($cursor['table_index'] >= count($cursor['tables'])),
                        'replaced' => $cursor['replaced'],
                        'error' => null,
                );
        }

        /**
         * Batched multi-row UPDATE: groups N row updates into a single
         * CASE WHEN SQL statement, reducing round-trips on slow MySQL.
         *
         * Turns this:
         *   UPDATE t SET col='a' WHERE id=1;  -- query 1
         *   UPDATE t SET col='b' WHERE id=2;  -- query 2
         *   ... (N queries)
         *
         * Into this:
         *   UPDATE t SET col = CASE id
         *     WHEN 1 THEN 'a'
         *     WHEN 2 THEN 'b'
         *   END WHERE id IN (1,2)  -- 1 query
         *
         * @param string $table    Table name.
         * @param string $pk_col   Primary key column name.
         * @param array  $updates  Array of { pk_val: mixed, cols: { col => new_val } }.
         * @return int Number of value replacements made.
         */
        private static function batch_update($table, $pk_col, $updates)
        {
                if (empty($updates)) {
                        return 0;
                }

                global $wpdb;

                // Group by columns being updated (usually just 1-2 cols like option_value, post_content).
                $col_values = array(); // col => [pk_val => new_val]
                $pk_vals = array();

                foreach ($updates as $row) {
                        $pk_val = $row['pk'];
                        $pk_vals[] = $pk_val;
                        foreach ($row['cols'] as $col => $new_val) {
                                if (!isset($col_values[$col])) {
                                        $col_values[$col] = array();
                                }
                                $col_values[$col][$pk_val] = $new_val;
                        }
                }

                if (empty($col_values)) {
                        return 0;
                }

                $replacements = 0;

                // Build one CASE WHEN per column, execute as single UPDATE.
                // Every identifier (table, column, PK column) is a %i placeholder
                // and every value is a %s placeholder passed to a SINGLE
                // wpdb::prepare() call — none of the SQL string is ever built
                // from raw interpolated identifiers or values.
                //
                // CRITICAL: wpdb::prepare() substitutes placeholders using
                // $prepare_args IN THE ORDER THEY APPEAR IN THE FINAL SQL
                // STRING, not the order they're pushed here. The SQL is
                // "UPDATE ... SET ... = CASE ... WHEN...THEN...(repeated)...
                // END WHERE ... IN (...)": identifiers first, then ALL
                // CASE/WHEN/THEN placeholders, THEN all IN(...) placeholders.
                // Interleaving [case_pk, case_val, case_pk] per row into one
                // flat array only works for a single row — with 2+ rows per
                // batch it desyncs every argument after the first, silently
                // shipping a malformed UPDATE instead of erroring. Building
                // CASE args and IN args in two SEPARATE passes below keeps
                // $prepare_args in the same order the placeholders actually
                // appear in the SQL, for any number of rows.
                foreach ($col_values as $col => $cases) {
                        $case_parts = array();
                        $case_args = array(); // CASE/WHEN/THEN args, in SQL order.
                        $in_vals = array();
                        $in_args = array(); // IN(...) args, in SQL order.

                        foreach ($cases as $case_pk => $case_val) {
                                $case_parts[] = 'WHEN %s THEN %s';
                                $case_args[] = $case_pk;  // PK value (prepared).
                                $case_args[] = $case_val; // New column value (prepared).
                                $in_vals[] = '%s';        // Placeholder for IN clause.
                                $in_args[] = $case_pk;  // PK value for IN clause (prepared).
                        }

                        if (empty($case_parts) || empty($in_vals)) {
                                continue;
                        }

                        // Leading identifiers (table, col, pk_col, pk_col again for the
                        // WHERE clause) first, then CASE args, THEN in_args — matches
                        // the placeholder order in the SQL string built below.
                        $prepare_args = array_merge(array($table, $col, $pk_col), $case_args, array($pk_col), $in_args);

                        $in_clause = implode(',', $in_vals);
                        $case_sql = implode("\n", $case_parts);

                        // $case_sql/$in_clause hold ONLY the literal, repeated
                        // placeholder tokens 'WHEN %s THEN %s' / '%s' (built two
                        // lines up from the ROW COUNT in this batch, never from any
                        // column value) — the actual PK/column values are in
                        // $prepare_args, supplied as normal wpdb::prepare() %s
                        // arguments below, one per token, in the same order the
                        // tokens appear in the assembled SQL string (see the long
                        // comment above this loop explaining that ordering). The
                        // static "expected N replacements" checker cannot trace a
                        // placeholder COUNT that only exists at runtime (it varies
                        // with the number of rows in this batch), so it undercounts.
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the static checker cannot count the %s/%i tokens hidden inside $case_sql/$in_clause at runtime.
                        $result = $wpdb->query($wpdb->prepare("UPDATE %i SET %i = CASE %i\n{$case_sql}\nEND WHERE %i IN ({$in_clause})", $prepare_args));

                        if (false !== $result) {
                                $replacements += count($cases);
                        }
                }

                return $replacements;
        }

        /**
         * Replace inside a value, honoring PHP serialization.
         *
         * Object-bearing payloads go through the same unserialize ->
         * serialize_replaced() round trip as non-object payloads:
         * unserialize() with 'allowed_classes' => false converts every
         * object into a __PHP_Incomplete_Class placeholder without ever
         * instantiating the real class.
         *
         * @param string $value Value.
         * @param array  $map   Map.
         * @return string
         */
        public static function replace_value($value, $map)
        {
                if (self::looks_serialized($value)) {
                        // Object-bearing payloads and non-object serialized values
                        // both go through the same safe unserialize ->
                        // serialize_replaced() round trip. The byte-level regex path
                        // below is reserved only for genuinely broken serialization
                        // that unserialize() itself cannot parse.
                        $un = @unserialize($value, array('allowed_classes' => false)); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
                        if (false !== $un || 'b:0;' === $value) {
                                return self::serialize_replaced($un, $map);
                        }
                        // Broken serialization (often from previous bad migrations): regex repair path.
                        return self::fix_serialized_lengths(self::apply_map($value, $map));
                }
                return self::apply_map($value, $map);
        }

        /**
         * Apply the replacement map CONTEXT-AWARE.
         *
         * Scheme-ful needles (https://host, //host, escaped variants) are
         * unambiguous → plain fast strtr. BARE-HOST needles are dangerous with
         * blind replacement: "domain.com" also matches inside
         * "abc@domain.com" (emails!) and "sub.domain.com" (other hosts).
         * Those are applied via regex with guards:
         *   (?<![\w.@-])  not preceded by @ (emails), . (subdomains), word chars
         *   (?![\w-])     not followed by more hostname characters
         *
         * @param string $value Value.
         * @param array  $map   Map.
         * @return string
         */
        public static function apply_map($value, $map)
        {
                $plain = array();
                $bare = array();
                foreach ($map as $from => $to) {
                        // Bare host = contains a dot, no scheme/slash/escape markers.
                        if (
                                false === strpos($from, '/') && false === strpos($from, '\\')
                                && false === strpos($from, '%') && false !== strpos($from, '.')
                        ) {
                                $bare[$from] = $to;
                        } else {
                                $plain[$from] = $to;
                        }
                }

                // Scheme-ful needles FIRST (they may also change the scheme, e.g.
                // http://old → https://new); bare-host regex only afterwards, so it
                // can't pre-empt the more specific rules.
                if ($plain) {
                        $value = strtr($value, $plain);
                }
                foreach ($bare as $from => $to) {
                        if (false !== strpos($value, $from)) {
                                $value = preg_replace(
                                        '/(?<![\w.@-])' . preg_quote($from, '/') . '(?![\w-])/i',
                                        str_replace(array('\\', '$'), array('\\\\', '\$'), $to),
                                        $value
                                );
                        }
                }
                return $value;
        }

        /**
         * Recursively rebuild the SERIALIZED-STRING representation of an
         * already-unserialize()d value, applying the replacement map to
         * every string it contains along the way — without ever writing a
         * property onto an object (objects coming out of unserialize(...,
         * ['allowed_classes' => false]) are always __PHP_Incomplete_Class,
         * and PHP throws a fatal Error the instant ANY property is written
         * to one).
         *
         * Only READS from objects (get_object_vars() is safe on an
         * incomplete object). The real class name survives via the
         * synthetic '__PHP_Incomplete_Class_Name' property PHP itself
         * attaches (stripped back out here so it never leaks into the
         * rebuilt output). Scalars are delegated to PHP's own serialize().
         *
         * @param mixed $data Already-unserialized value.
         * @param array $map  Map.
         * @return string Serialized-string representation, map applied.
         */
        private static function serialize_replaced($data, $map)
        {
                if (is_string($data)) {
                        // Nested serialization happens (widgets!).
                        $new = self::looks_serialized($data) ? self::replace_value($data, $map) : self::apply_map($data, $map);
                        return 's:' . strlen($new) . ':"' . $new . '";';
                }
                if (is_array($data)) {
                        $body = '';
                        $count = 0;
                        foreach ($data as $k => $v) {
                                if (is_string($k)) {
                                        $new_k = self::apply_map($k, $map);
                                        $body .= 's:' . strlen($new_k) . ':"' . $new_k . '";';
                                } else {
                                        $body .= serialize($k);
                                }
                                $body .= self::serialize_replaced($v, $map);
                                $count++;
                        }
                        return 'a:' . $count . ':{' . $body . '}';
                }
                if (is_object($data)) {
                        $vars = get_object_vars($data);
                        // A real (non-incomplete) object exposes its own class name
                        // directly; an incomplete one (the normal case here, since
                        // every object comes through allowed_classes=>false) carries
                        // it in this synthetic property instead — strip it out so it
                        // never gets serialized back as a fake extra property.
                        $class_name = isset($vars['__PHP_Incomplete_Class_Name']) ? $vars['__PHP_Incomplete_Class_Name'] : get_class($data);
                        unset($vars['__PHP_Incomplete_Class_Name']);
                        $body = '';
                        $count = 0;
                        foreach ($vars as $k => $v) {
                                // Property names are NOT run through apply_map(): a
                                // literal key rename is never a URL/path this plugin
                                // should touch, and mangled keys contain the class
                                // name embedded with null bytes, which apply_map()'s
                                // regex path could otherwise corrupt.
                                $body .= serialize($k);
                                $body .= self::serialize_replaced($v, $map);
                                $count++;
                        }
                        return 'O:' . strlen($class_name) . ':"' . $class_name . '":' . $count . ':{' . $body . '}';
                }
                // int/float/bool/null: never risk a property write, so PHP's
                // own serialize() is always safe and byte-correct here.
                return serialize($data);
        }

        /**
         * Columns that must NEVER be touched by search-replace.
         *
         * Hash/token/secret-bearing columns (password/activation hashes,
         * session tokens, API keys, signed payloads) must stay byte-identical
         * — blind replacement on a hash containing a URL fragment would
         * silently break logins/licenses.
         *
         * @param string $table  Table name (tmp-prefixed).
         * @param string $column Column name.
         * @return bool
         */
        private static function is_protected_column($table, $column)
        {
                $col = strtolower($column);

                // Universal: hash/token/secret-bearing column names, any table.
                $protected_cols = apply_filters(
                        'hostwpio_fm_protected_columns',
                        array(
                                'user_pass',
                                'user_activation_key',
                                'session_key',
                                'password',
                                'hash',
                                'token',
                                'secret',
                                'consumer_key',
                                'consumer_secret',
                                'signature',
                                'license_key',
                        )
                );
                foreach ($protected_cols as $name) {
                        if ($col === $name || false !== strpos($col, $name)) {
                                return true;
                        }
                }

                return false;
        }

        /**
         * Serialized-data sniff (cheap).
         *
         * @param string $value Value.
         * @return bool
         */
        private static function looks_serialized($value)
        {
                if (!is_string($value) || strlen($value) < 4) {
                        return false;
                }
                return (bool) preg_match('/^([asObid]):/', $value);
        }

        /**
         * Recount s:N:"..." lengths after blind string replacement.
         *
         * @param string $value Serialized-ish string.
         * @return string
         */
        private static function fix_serialized_lengths($value)
        {
                return preg_replace_callback(
                        '/s:(\d+):"(.*?)";/s',
                        function ($m) {
                                return 's:' . strlen($m[2]) . ':"' . $m[2] . '";';
                        },
                        $value
                );
        }
}
