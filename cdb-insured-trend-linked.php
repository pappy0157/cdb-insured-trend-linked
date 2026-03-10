<?php
/**
 * Plugin Name: CDB Insured Trend (Linked with Company Score)
 * Description: company 投稿に「被保険者数の推移」データを登録し、折れ線グラフ・増減サマリー・詳細テーブルを表示。既存の CDB Company Score & Chart の employees_count メタへ最新値を自動同期します。
 * Version: 1.0.0
 * Author: GlobalDreamJapan
 * License: GPL-2.0+
 */

if (!defined('ABSPATH')) exit;

final class CDB_Insured_Trend_Linked_Plugin {

    const META_ROWS          = '_cdb_insured_trend_rows';
    const META_LATEST        = '_cdb_insured_trend_latest_count';
    const META_LATEST_MONTH  = '_cdb_insured_trend_latest_month';
    const NONCE              = 'cdb_insured_trend_nonce';

    // 既存プラグインの設定キー
    const SCORE_OPTION_KEY   = 'cdb_company_score_settings';

    public function __construct() {
        add_action('add_meta_boxes', [$this, 'add_meta_boxes']);
        add_action('save_post_company', [$this, 'save_post'], 10, 3);

        add_shortcode('cdb_insured_trend', [$this, 'shortcode']);

        add_action('admin_enqueue_scripts', [$this, 'admin_enqueue']);
        add_action('wp_enqueue_scripts', [$this, 'frontend_enqueue']);

        add_action('admin_menu', [$this, 'register_tools_page']);
        add_action('admin_post_cdb_insured_trend_resync', [$this, 'handle_resync']);
    }

    /* =========================
     * Admin UI
     * ========================= */
    public function add_meta_boxes() {
        add_meta_box(
            'cdb_insured_trend_box',
            '被保険者数の推移',
            [$this, 'render_meta_box'],
            'company',
            'normal',
            'high'
        );
    }

    public function admin_enqueue($hook) {
        global $post;

        if (!in_array($hook, ['post.php', 'post-new.php', 'tools_page_cdb-insured-trend-tools'], true)) {
            return;
        }

        wp_register_style('cdb-insured-trend-admin', false, [], '1.0.0');
        wp_enqueue_style('cdb-insured-trend-admin');
        wp_add_inline_style('cdb-insured-trend-admin', $this->admin_css());

        wp_register_script('cdb-insured-trend-admin', '', [], '1.0.0', true);
        wp_enqueue_script('cdb-insured-trend-admin');
        wp_add_inline_script('cdb-insured-trend-admin', $this->admin_js());

        if ($post && $post->post_type === 'company') {
            return;
        }
    }

    public function frontend_enqueue() {
        wp_register_style('cdb-insured-trend-front', false, [], '1.0.0');
        wp_enqueue_style('cdb-insured-trend-front');
        wp_add_inline_style('cdb-insured-trend-front', $this->frontend_css());
    }

    public function render_meta_box($post) {
        wp_nonce_field('cdb_insured_trend_save', self::NONCE);

        $rows = get_post_meta($post->ID, self::META_ROWS, true);
        if (!is_array($rows)) {
            $rows = [];
        }

        usort($rows, function($a, $b) {
            return strcmp((string)($a['month'] ?? ''), (string)($b['month'] ?? ''));
        });

        $sync_key = $this->get_company_score_employees_meta_key();
        $latest   = get_post_meta($post->ID, self::META_LATEST, true);
        $latest_m = get_post_meta($post->ID, self::META_LATEST_MONTH, true);

        echo '<div class="cdb-it-admin-box">';
        echo '<p class="cdb-it-note">年月ごとの被保険者数を登録してください。保存時に、最新月の値を既存の企業スコアプラグインの従業員数メタへ自動同期します。</p>';
        echo '<div class="cdb-it-sync-info">';
        echo '<strong>同期先メタキー:</strong> <code>' . esc_html($sync_key) . '</code>';
        if ($latest_m !== '' && $latest !== '') {
            echo '　/　<strong>現在の最新同期値:</strong> <code>' . esc_html($latest_m) . '</code> → <code>' . esc_html(number_format((int)$latest)) . '</code>';
        }
        echo '</div>';

        echo '<table class="widefat striped cdb-it-table">';
        echo '<thead><tr>';
        echo '<th style="width:170px;">年月</th>';
        echo '<th style="width:170px;">被保険者数</th>';
        echo '<th>備考</th>';
        echo '<th style="width:90px;">操作</th>';
        echo '</tr></thead>';
        echo '<tbody id="cdb-it-rows">';

        if (empty($rows)) {
            $rows[] = ['month' => '', 'count' => '', 'note' => ''];
        }

        foreach ($rows as $i => $row) {
            $this->render_admin_row($i, $row);
        }

        echo '</tbody>';
        echo '</table>';

        echo '<div class="cdb-it-actions">';
        echo '<button type="button" class="button button-primary" id="cdb-it-add-row">行を追加</button>';
        echo '</div>';

        echo '<p class="description">※ 同じ年月が複数ある場合は、最後の値が優先されます。';
        echo '※ 最新月の被保険者数が、会社スコア側の従業員数として自動同期されます。</p>';

        echo '</div>';

        echo '<script type="text/template" id="tmpl-cdb-it-row">';
        $this->render_admin_row('__INDEX__', ['month' => '', 'count' => '', 'note' => '']);
        echo '</script>';
    }

    private function render_admin_row($index, $row) {
        $month = esc_attr($row['month'] ?? '');
        $count = esc_attr($row['count'] ?? '');
        $note  = esc_attr($row['note'] ?? '');

        echo '<tr class="cdb-it-row">';
        echo '<td><input type="month" name="cdb_insured_trend[' . esc_attr($index) . '][month]" value="' . $month . '" /></td>';
        echo '<td><input type="number" min="0" step="1" name="cdb_insured_trend[' . esc_attr($index) . '][count]" value="' . $count . '" placeholder="例: 128" /></td>';
        echo '<td><input type="text" name="cdb_insured_trend[' . esc_attr($index) . '][note]" value="' . $note . '" placeholder="任意: 拠点増設・組織再編・採用強化など" /></td>';
        echo '<td><button type="button" class="button-link-delete cdb-it-remove">削除</button></td>';
        echo '</tr>';
    }

    /* =========================
     * Save / Sync
     * ========================= */
    public function save_post($post_id, $post, $update) {
        if (!isset($_POST[self::NONCE]) || !wp_verify_nonce($_POST[self::NONCE], 'cdb_insured_trend_save')) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (!$post || $post->post_type !== 'company') {
            return;
        }

        $raw_rows = $_POST['cdb_insured_trend'] ?? [];
        $cleaned  = [];

        if (is_array($raw_rows)) {
            foreach ($raw_rows as $row) {
                $month = isset($row['month']) ? sanitize_text_field(wp_unslash($row['month'])) : '';
                $count = isset($row['count']) ? absint($row['count']) : 0;
                $note  = isset($row['note']) ? sanitize_text_field(wp_unslash($row['note'])) : '';

                if ($month === '' && $count === 0 && $note === '') {
                    continue;
                }

                if (!$this->is_valid_month($month)) {
                    continue;
                }

                $cleaned[] = [
                    'month' => $month,
                    'count' => $count,
                    'note'  => $note,
                ];
            }
        }

        usort($cleaned, function($a, $b) {
            return strcmp($a['month'], $b['month']);
        });

        // 同年月は後勝ち
        $deduped = [];
        foreach ($cleaned as $row) {
            $deduped[$row['month']] = $row;
        }
        $cleaned = array_values($deduped);

        if (empty($cleaned)) {
            delete_post_meta($post_id, self::META_ROWS);
            delete_post_meta($post_id, self::META_LATEST);
            delete_post_meta($post_id, self::META_LATEST_MONTH);

            // 推移データがなくなったら company score 側の employees_count も削除したい場合は有効化
            // delete_post_meta($post_id, $this->get_company_score_employees_meta_key());

            return;
        }

        update_post_meta($post_id, self::META_ROWS, $cleaned);

        $latest_row = end($cleaned);
        $latest_count = isset($latest_row['count']) ? absint($latest_row['count']) : 0;
        $latest_month = isset($latest_row['month']) ? sanitize_text_field($latest_row['month']) : '';

        update_post_meta($post_id, self::META_LATEST, $latest_count);
        update_post_meta($post_id, self::META_LATEST_MONTH, $latest_month);

        // 既存会社スコアプラグイン側の従業員数メタへ同期
        $sync_key = $this->get_company_score_employees_meta_key();
        update_post_meta($post_id, $sync_key, $latest_count);
    }

    private function get_company_score_employees_meta_key() {
        $settings = get_option(self::SCORE_OPTION_KEY, []);
        if (
            is_array($settings) &&
            isset($settings['metakeys']) &&
            is_array($settings['metakeys']) &&
            !empty($settings['metakeys']['employees_count'])
        ) {
            return sanitize_text_field($settings['metakeys']['employees_count']);
        }
        return '_employees_count';
    }

    private function is_valid_month($month) {
        return is_string($month) && preg_match('/^\d{4}\-(0[1-9]|1[0-2])$/', $month);
    }

    /* =========================
     * Tools Page / Bulk Resync
     * ========================= */
    public function register_tools_page() {
        add_management_page(
            'CDB 被保険者推移 同期ツール',
            'CDB 被保険者推移 同期',
            'manage_options',
            'cdb-insured-trend-tools',
            [$this, 'render_tools_page']
        );
    }

    public function render_tools_page() {
        if (!current_user_can('manage_options')) return;

        $sync_key = $this->get_company_score_employees_meta_key();

        $company_count = wp_count_posts('company');
        $published = isset($company_count->publish) ? (int)$company_count->publish : 0;

        ?>
        <div class="wrap">
            <h1>CDB 被保険者推移 同期ツール</h1>

            <?php if (isset($_GET['resynced'])): ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php echo esc_html((int) $_GET['resynced']); ?> 件の company 投稿を同期しました。</p>
                </div>
            <?php endif; ?>

            <div class="card" style="max-width:900px;padding:18px;">
                <h2>概要</h2>
                <p>このツールは、保存済みの被保険者推移データから最新月の値を取得し、既存の企業スコアプラグイン側の従業員数メタへ再同期します。</p>
                <p><strong>同期先メタキー:</strong> <code><?php echo esc_html($sync_key); ?></code></p>
                <p><strong>公開中の company 投稿数:</strong> <?php echo esc_html(number_format($published)); ?> 件</p>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('cdb_insured_trend_resync_all', 'cdb_insured_trend_resync_nonce'); ?>
                    <input type="hidden" name="action" value="cdb_insured_trend_resync">
                    <p>
                        <button type="submit" class="button button-primary">全 company を再同期する</button>
                    </p>
                </form>
            </div>
        </div>
        <?php
    }

    public function handle_resync() {
        if (!current_user_can('manage_options')) {
            wp_die('権限がありません。');
        }

        if (
            !isset($_POST['cdb_insured_trend_resync_nonce']) ||
            !wp_verify_nonce($_POST['cdb_insured_trend_resync_nonce'], 'cdb_insured_trend_resync_all')
        ) {
            wp_die('不正なリクエストです。');
        }

        $sync_key = $this->get_company_score_employees_meta_key();
        $resynced = 0;

        $query = new WP_Query([
            'post_type'      => 'company',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);

        if (!empty($query->posts)) {
            foreach ($query->posts as $post_id) {
                $rows = get_post_meta($post_id, self::META_ROWS, true);
                if (!is_array($rows) || empty($rows)) {
                    continue;
                }

                usort($rows, function($a, $b) {
                    return strcmp((string)($a['month'] ?? ''), (string)($b['month'] ?? ''));
                });

                $latest_row = end($rows);
                $latest_count = isset($latest_row['count']) ? absint($latest_row['count']) : 0;
                $latest_month = isset($latest_row['month']) ? sanitize_text_field($latest_row['month']) : '';

                update_post_meta($post_id, self::META_LATEST, $latest_count);
                update_post_meta($post_id, self::META_LATEST_MONTH, $latest_month);
                update_post_meta($post_id, $sync_key, $latest_count);

                $resynced++;
            }
        }

        wp_safe_redirect(add_query_arg([
            'page'     => 'cdb-insured-trend-tools',
            'resynced' => $resynced,
        ], admin_url('tools.php')));
        exit;
    }

    /* =========================
     * Shortcode
     * ========================= */
    public function shortcode($atts = []) {
        $atts = shortcode_atts([
            'id'            => get_the_ID(),
            'title'         => '被保険者数の推移',
            'show_table'    => '1',
            'show_summary'  => '1',
            'height'        => '340',
            'line_color'    => '#2563eb',
            'accent_color'  => '#0f172a',
            'bg_color'      => '#ffffff',
        ], $atts, 'cdb_insured_trend');

        $post_id = absint($atts['id']);
        if (!$post_id) {
            return '';
        }

        $rows = get_post_meta($post_id, self::META_ROWS, true);
        if (!is_array($rows) || empty($rows)) {
            return '<div class="cdb-insured-trend-empty">被保険者数の推移データはまだ登録されていません。</div>';
        }

        usort($rows, function($a, $b) {
            return strcmp((string)($a['month'] ?? ''), (string)($b['month'] ?? ''));
        });

        $labels = [];
        $values = [];

        foreach ($rows as $row) {
            $labels[] = $this->format_month_label($row['month']);
            $values[] = (int) ($row['count'] ?? 0);
        }

        $summary = $this->build_summary($rows);

        $chart_id = 'cdb-it-' . $post_id . '-' . wp_rand(1000, 9999);
        $svg = $this->build_svg_chart($labels, $values, [
            'height'       => max(260, absint($atts['height'])),
            'line_color'   => sanitize_hex_color($atts['line_color']) ?: '#2563eb',
            'accent_color' => sanitize_hex_color($atts['accent_color']) ?: '#0f172a',
            'bg_color'     => sanitize_hex_color($atts['bg_color']) ?: '#ffffff',
        ]);

        ob_start();
        ?>
        <section id="<?php echo esc_attr($chart_id); ?>" class="cdb-insured-trend-wrap">
            <div class="cdb-insured-trend-head">
                <div>
                    <h3 class="cdb-insured-trend-title"><?php echo esc_html($atts['title']); ?></h3>
                    <div class="cdb-insured-trend-meta">対象件数: <?php echo esc_html(number_format(count($rows))); ?>ヶ月分</div>
                </div>
            </div>

            <?php if ($atts['show_summary'] === '1') : ?>
                <div class="cdb-insured-trend-summary">
                    <div class="cdb-it-card">
                        <div class="cdb-it-label">最新</div>
                        <div class="cdb-it-value"><?php echo esc_html(number_format($summary['latest'])); ?></div>
                        <div class="cdb-it-sub"><?php echo esc_html($summary['latest_month']); ?></div>
                    </div>
                    <div class="cdb-it-card">
                        <div class="cdb-it-label">前回比</div>
                        <div class="cdb-it-value <?php echo esc_attr($summary['diff_class']); ?>"><?php echo esc_html($summary['diff_text']); ?></div>
                        <div class="cdb-it-sub"><?php echo esc_html($summary['prev_month']); ?> 比較</div>
                    </div>
                    <div class="cdb-it-card">
                        <div class="cdb-it-label">最大値</div>
                        <div class="cdb-it-value"><?php echo esc_html(number_format($summary['max'])); ?></div>
                        <div class="cdb-it-sub"><?php echo esc_html($summary['max_month']); ?></div>
                    </div>
                    <div class="cdb-it-card">
                        <div class="cdb-it-label">最小値</div>
                        <div class="cdb-it-value"><?php echo esc_html(number_format($summary['min'])); ?></div>
                        <div class="cdb-it-sub"><?php echo esc_html($summary['min_month']); ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="cdb-insured-trend-chart">
                <?php echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </div>

            <?php if ($atts['show_table'] === '1') : ?>
                <div class="cdb-insured-trend-table-wrap">
                    <table class="cdb-insured-trend-table">
                        <thead>
                            <tr>
                                <th>年月</th>
                                <th>被保険者数</th>
                                <th>前回比</th>
                                <th>増減率</th>
                                <th>備考</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $i => $row) :
                                $current = (int) ($row['count'] ?? 0);
                                $prev    = isset($rows[$i - 1]) ? (int) $rows[$i - 1]['count'] : null;
                                $diff    = is_null($prev) ? null : ($current - $prev);
                                $rate    = (is_null($prev) || $prev === 0) ? null : (($diff / $prev) * 100);
                            ?>
                                <tr>
                                    <td><?php echo esc_html($this->format_month_label($row['month'])); ?></td>
                                    <td><?php echo esc_html(number_format($current)); ?></td>
                                    <td>
                                        <?php
                                        if (is_null($diff)) {
                                            echo '—';
                                        } else {
                                            echo esc_html(($diff > 0 ? '+' : '') . number_format($diff));
                                        }
                                        ?>
                                    </td>
                                    <td>
                                        <?php
                                        if (is_null($rate)) {
                                            echo '—';
                                        } else {
                                            echo esc_html(($rate > 0 ? '+' : '') . number_format($rate, 1) . '%');
                                        }
                                        ?>
                                    </td>
                                    <td><?php echo esc_html($row['note'] ?? ''); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
        return ob_get_clean();
    }

    /* =========================
     * Helpers
     * ========================= */
    private function build_summary(array $rows) {
        $counts = array_map(function($row) {
            return (int) ($row['count'] ?? 0);
        }, $rows);

        $latest_index = count($rows) - 1;
        $latest       = $counts[$latest_index];
        $latest_month = $this->format_month_label($rows[$latest_index]['month']);

        $prev         = $latest_index > 0 ? $counts[$latest_index - 1] : null;
        $prev_month   = $latest_index > 0 ? $this->format_month_label($rows[$latest_index - 1]['month']) : '前月';
        $diff         = is_null($prev) ? null : ($latest - $prev);

        $max = max($counts);
        $min = min($counts);

        $max_month = '';
        $min_month = '';

        foreach ($rows as $row) {
            if ((int)$row['count'] === $max && $max_month === '') {
                $max_month = $this->format_month_label($row['month']);
            }
            if ((int)$row['count'] === $min && $min_month === '') {
                $min_month = $this->format_month_label($row['month']);
            }
        }

        return [
            'latest'       => $latest,
            'latest_month' => $latest_month,
            'prev_month'   => $prev_month,
            'diff_text'    => is_null($diff) ? '—' : (($diff > 0 ? '+' : '') . number_format($diff)),
            'diff_class'   => is_null($diff) ? '' : ($diff > 0 ? 'is-up' : ($diff < 0 ? 'is-down' : 'is-flat')),
            'max'          => $max,
            'max_month'    => $max_month,
            'min'          => $min,
            'min_month'    => $min_month,
        ];
    }

    private function format_month_label($month) {
        if (!$this->is_valid_month($month)) {
            return (string) $month;
        }
        list($y, $m) = explode('-', $month);
        return sprintf('%d年%d月', (int)$y, (int)$m);
    }

    private function build_svg_chart(array $labels, array $values, array $args = []) {
        $height       = (int) ($args['height'] ?? 340);
        $line_color   = $args['line_color'] ?? '#2563eb';
        $accent_color = $args['accent_color'] ?? '#0f172a';
        $bg_color     = $args['bg_color'] ?? '#ffffff';

        $width   = 1000;
        $pad_l   = 76;
        $pad_r   = 26;
        $pad_t   = 28;
        $pad_b   = 64;
        $inner_w = $width - $pad_l - $pad_r;
        $inner_h = $height - $pad_t - $pad_b;

        $max = max($values);
        $min = min($values);

        if ($max === $min) {
            $max += 1;
            $min = max(0, $min - 1);
        }

        $range = max(1, $max - $min);
        $steps = 5;
        $grid_lines = [];
        $points = [];
        $area_points = [];
        $labels_svg = [];
        $dots = [];

        for ($i = 0; $i <= $steps; $i++) {
            $y = $pad_t + ($inner_h / $steps) * $i;
            $val = $max - (($range / $steps) * $i);

            $grid_lines[] = sprintf(
                '<line x1="%1$d" y1="%2$.2f" x2="%3$d" y2="%2$.2f" stroke="#e5e7eb" stroke-width="1" />
                 <text x="%4$d" y="%5$.2f" font-size="12" text-anchor="end" fill="#64748b">%6$s</text>',
                $pad_l,
                $y,
                $width - $pad_r,
                $pad_l - 10,
                $y + 4,
                esc_html(number_format((int) round($val)))
            );
        }

        $count = count($values);
        foreach ($values as $i => $value) {
            $x = $count === 1 ? ($pad_l + ($inner_w / 2)) : ($pad_l + ($inner_w * $i / ($count - 1)));
            $y = $pad_t + ($inner_h * (($max - $value) / $range));

            $points[] = sprintf('%.2f,%.2f', $x, $y);
            $area_points[] = sprintf('%.2f,%.2f', $x, $y);

            $dots[] = sprintf(
                '<circle cx="%.2f" cy="%.2f" r="4.5" fill="%s" stroke="#ffffff" stroke-width="2"><title>%s: %s</title></circle>',
                $x,
                $y,
                esc_attr($line_color),
                esc_html($labels[$i]),
                esc_html(number_format($value))
            );

            $anchor = 'middle';
            if ($i === 0) $anchor = 'start';
            if ($i === $count - 1) $anchor = 'end';

            $labels_svg[] = sprintf(
                '<text x="%.2f" y="%d" font-size="12" text-anchor="%s" fill="#64748b">%s</text>',
                $x,
                $height - 20,
                $anchor,
                esc_html($labels[$i])
            );
        }

        $polyline = implode(' ', $points);

        $area = implode(' ', array_merge(
            [sprintf('%d,%d', $pad_l, $height - $pad_b)],
            $area_points,
            [sprintf('%d,%d', $width - $pad_r, $height - $pad_b)]
        ));

        $gid = 'cdb-it-grad-' . wp_rand(1000, 9999);

        return sprintf(
            '<svg class="cdb-it-svg" viewBox="0 0 %1$d %2$d" role="img" aria-label="被保険者数の推移グラフ" xmlns="http://www.w3.org/2000/svg">
                <defs>
                    <linearGradient id="%7$s" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%%" stop-color="%3$s" stop-opacity="0.25" />
                        <stop offset="100%%" stop-color="%3$s" stop-opacity="0.03" />
                    </linearGradient>
                </defs>
                <rect x="0" y="0" width="%1$d" height="%2$d" rx="20" fill="%4$s" />
                %5$s
                <line x1="%6$d" y1="%8$d" x2="%9$d" y2="%8$d" stroke="#cbd5e1" stroke-width="1.2" />
                <polygon points="%10$s" fill="url(#%7$s)" />
                <polyline points="%11$s" fill="none" stroke="%3$s" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" />
                %12$s
                %13$s
            </svg>',
            $width,
            $height,
            esc_attr($line_color),
            esc_attr($bg_color),
            implode('', $grid_lines),
            $pad_l,
            esc_attr($gid),
            $height - $pad_b,
            $width - $pad_r,
            $area,
            $polyline,
            implode('', $dots),
            implode('', $labels_svg)
        );
    }

    /* =========================
     * CSS / JS
     * ========================= */
    private function admin_css() {
        return <<<CSS
.cdb-it-admin-box{padding-top:6px}
.cdb-it-note{margin:0 0 12px;color:#334155}
.cdb-it-sync-info{
    margin:0 0 14px;
    padding:10px 12px;
    background:#f8fafc;
    border:1px solid #e2e8f0;
    border-radius:10px;
}
.cdb-it-table input[type="month"],
.cdb-it-table input[type="number"],
.cdb-it-table input[type="text"]{
    width:100%;
}
.cdb-it-table td{vertical-align:middle}
.cdb-it-actions{margin-top:12px}
CSS;
    }

    private function admin_js() {
        return <<<JS
(function(){
    function resetIndexes() {
        var rows = document.querySelectorAll('#cdb-it-rows .cdb-it-row');
        rows.forEach(function(row, index){
            row.querySelectorAll('input').forEach(function(input){
                input.name = input.name.replace(/cdb_insured_trend\\[[^\\]]+\\]/, 'cdb_insured_trend[' + index + ']');
            });
        });
    }

    document.addEventListener('click', function(e){
        if (e.target && e.target.id === 'cdb-it-add-row') {
            e.preventDefault();
            var tmpl = document.getElementById('tmpl-cdb-it-row');
            var tbody = document.getElementById('cdb-it-rows');
            if (!tmpl || !tbody) return;
            var index = tbody.querySelectorAll('.cdb-it-row').length;
            var html = tmpl.innerHTML.replace(/__INDEX__/g, index);
            tbody.insertAdjacentHTML('beforeend', html);
        }

        if (e.target && e.target.classList.contains('cdb-it-remove')) {
            e.preventDefault();
            var row = e.target.closest('.cdb-it-row');
            if (row) row.remove();
            resetIndexes();
        }
    });
})();
JS;
    }

    private function frontend_css() {
        return <<<CSS
.cdb-insured-trend-wrap{
    border:1px solid #e5e7eb;
    border-radius:20px;
    padding:24px;
    background:#ffffff;
    box-shadow:0 14px 34px rgba(15,23,42,.06);
    margin:24px 0;
}
.cdb-insured-trend-head{
    display:flex;
    align-items:flex-end;
    justify-content:space-between;
    gap:12px;
    margin-bottom:18px;
}
.cdb-insured-trend-title{
    margin:0;
    font-size:24px;
    line-height:1.35;
    color:#0f172a;
    font-weight:800;
}
.cdb-insured-trend-meta{
    margin-top:6px;
    font-size:13px;
    color:#64748b;
}
.cdb-insured-trend-summary{
    display:grid;
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:14px;
    margin-bottom:20px;
}
.cdb-it-card{
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:16px;
    background:linear-gradient(180deg,#ffffff 0%,#f8fafc 100%);
}
.cdb-it-label{
    font-size:12px;
    color:#64748b;
    margin-bottom:8px;
}
.cdb-it-value{
    font-size:28px;
    font-weight:800;
    line-height:1.2;
    color:#0f172a;
}
.cdb-it-value.is-up{color:#16a34a}
.cdb-it-value.is-down{color:#dc2626}
.cdb-it-value.is-flat{color:#0f172a}
.cdb-it-sub{
    margin-top:6px;
    font-size:12px;
    color:#64748b;
}
.cdb-insured-trend-chart{
    margin:8px 0 22px;
}
.cdb-it-svg{
    width:100%;
    height:auto;
    display:block;
}
.cdb-insured-trend-table-wrap{
    overflow:auto;
}
.cdb-insured-trend-table{
    width:100%;
    min-width:760px;
    border-collapse:collapse;
}
.cdb-insured-trend-table th,
.cdb-insured-trend-table td{
    border-bottom:1px solid #e5e7eb;
    padding:12px 10px;
    text-align:left;
    font-size:14px;
}
.cdb-insured-trend-table th{
    background:#f8fafc;
    color:#334155;
    font-weight:700;
}
.cdb-insured-trend-table td{
    color:#0f172a;
}
.cdb-insured-trend-empty{
    padding:18px 20px;
    border:1px dashed #cbd5e1;
    border-radius:16px;
    background:#f8fafc;
    color:#475569;
    margin:24px 0;
}
@media (max-width: 900px){
    .cdb-insured-trend-summary{
        grid-template-columns:repeat(2,minmax(0,1fr));
    }
}
@media (max-width: 640px){
    .cdb-insured-trend-wrap{
        padding:16px;
        border-radius:16px;
    }
    .cdb-insured-trend-head{
        display:block;
    }
    .cdb-insured-trend-title{
        font-size:20px;
    }
    .cdb-insured-trend-summary{
        grid-template-columns:1fr;
    }
}
CSS;
    }
}

new CDB_Insured_Trend_Linked_Plugin();