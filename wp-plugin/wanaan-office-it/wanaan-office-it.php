<?php
/**
 * Plugin Name: Wanaan Office IT
 * Description: Lets the Wanaan AI office's IT Manager read the site and make small, checked changes: page text (Elementor too), Rank Math titles, descriptions and hiding a page from Google, blog drafts, publishing and simple product prices. Sign-in is a WordPress application password of a dedicated user; that user's role limits what can be done.
 * Version: 1.3.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Wanaan
 */

if (! defined('ABSPATH')) {
    exit;
}

final class Wanaan_Office_IT
{
    const NS = 'wanaan-office/v1';

    /** What the office may read and change: pages, posts, products and the rental car pages (/rent/). */
    const TYPES = ['page', 'post', 'product', 'rbfw_item'];

    /** Settings keys inside an Elementor widget that hold words a visitor reads. */
    const TEXT_KEYS = ['title', 'editor', 'text', 'description', 'description_text', 'title_text', 'heading', 'content', 'caption', 'button_text', 'tab_title', 'tab_content', 'item_title', 'item_description', 'testimonial_content', 'testimonial_name', 'testimonial_job', 'prefix', 'suffix', 'alert_title', 'alert_description', 'inner_text', 'before_text', 'after_text', 'highlighted_text', 'rotating_text', 'link_text', 'placeholder'];

    public static function boot()
    {
        add_action('rest_api_init', [self::class, 'routes']);
    }

    public static function routes()
    {
        $can = function () {
            // The office's own user only: it edits, and it is never an administrator.
            return current_user_can('edit_posts') && ! current_user_can('manage_options');
        };
        $id = ['id' => ['validate_callback' => function ($v) {
            return is_numeric($v) && (int) $v > 0;
        }]];

        register_rest_route(self::NS, '/status', ['methods' => 'GET', 'callback' => [self::class, 'status'], 'permission_callback' => $can]);
        register_rest_route(self::NS, '/titles', ['methods' => 'GET', 'callback' => [self::class, 'titles'], 'permission_callback' => $can]);
        register_rest_route(self::NS, '/find', ['methods' => 'GET', 'callback' => [self::class, 'find'], 'permission_callback' => $can]);
        register_rest_route(self::NS, '/item/(?P<id>\d+)', ['methods' => 'GET', 'callback' => [self::class, 'item'], 'permission_callback' => $can, 'args' => $id]);
        register_rest_route(self::NS, '/item/(?P<id>\d+)/text', ['methods' => 'POST', 'callback' => [self::class, 'text'], 'permission_callback' => $can, 'args' => $id]);
        register_rest_route(self::NS, '/item/(?P<id>\d+)/seo', ['methods' => 'POST', 'callback' => [self::class, 'seo'], 'permission_callback' => $can, 'args' => $id]);
        register_rest_route(self::NS, '/item/(?P<id>\d+)/status', ['methods' => 'POST', 'callback' => [self::class, 'set_status'], 'permission_callback' => $can, 'args' => $id]);
        register_rest_route(self::NS, '/item/(?P<id>\d+)/price', ['methods' => 'POST', 'callback' => [self::class, 'price'], 'permission_callback' => $can, 'args' => $id]);
        register_rest_route(self::NS, '/draft', ['methods' => 'POST', 'callback' => [self::class, 'draft'], 'permission_callback' => $can]);
    }

    // ── Reading ──

    public static function status()
    {
        $user = wp_get_current_user();

        return [
            'plugin' => '1.3.0',
            'site' => home_url('/'),
            'user' => $user->user_login,
            'roles' => array_values($user->roles),
            'can' => [
                'edit_pages' => current_user_can('edit_pages'),
                'edit_others_pages' => current_user_can('edit_others_pages'),
                'publish_posts' => current_user_can('publish_posts'),
                'edit_products' => current_user_can('edit_products'),
                'manage_options' => current_user_can('manage_options'),
            ],
            'has' => [
                'elementor' => defined('ELEMENTOR_VERSION'),
                'rank_math' => class_exists('RankMath'),
                'polylang' => function_exists('pll_get_post_language'),
                'woocommerce' => function_exists('wc_get_product'),
            ],
            'front_pages' => self::front_pages(),
        ];
    }

    public static function find(WP_REST_Request $request)
    {
        $q = sanitize_text_field((string) $request->get_param('q'));
        $types = self::types();
        $type = (string) $request->get_param('type');
        if (in_array($type, $types, true)) {
            $types = [$type];
        }
        $args = ['post_type' => $types, 'post_status' => ['publish', 'draft', 'pending', 'future', 'private'], 'posts_per_page' => 20, 'orderby' => 'relevance', 'lang' => ''];
        if (ctype_digit($q)) {
            $args['p'] = (int) $q;
            unset($args['orderby']);
        } elseif (preg_match('~^https?://~i', $q)) {
            $found = url_to_postid($q);
            if (! $found) {
                return [];
            }
            $args['p'] = $found;
            unset($args['orderby']);
        } else {
            $args['s'] = $q;
        }
        $posts = get_posts($args);
        $front = self::front_pages();

        $posts = array_filter($posts, function ($post) {
            return current_user_can('edit_post', $post->ID);
        });

        return array_values(array_map(function ($post) use ($front) {
            return self::summary($post, $front);
        }, $posts));
    }

    public static function item(WP_REST_Request $request)
    {
        $post = self::post_or_error($request);
        if (is_wp_error($post)) {
            return $post;
        }
        $out = self::summary($post, self::front_pages());
        $out['seo'] = self::seo_values($post->ID);
        $out['excerpt'] = $post->post_excerpt;
        $out['texts'] = self::texts($post);
        if (function_exists('pll_get_post_translations')) {
            $out['translations'] = pll_get_post_translations($post->ID);
        }
        if ($post->post_type === 'product' && function_exists('wc_get_product')) {
            $product = wc_get_product($post->ID);
            if ($product) {
                $out['product'] = ['kind' => $product->get_type(), 'regular_price' => $product->get_regular_price(), 'sale_price' => $product->get_sale_price()];
            }
        }

        return $out;
    }

    /**
     * Every published page, post, product and rental car with its Google title as it
     * is set now: one short row each, a page of rows at a time, so the whole site can
     * be checked without reading every page.
     */
    public static function titles(WP_REST_Request $request)
    {
        $types = self::types();
        $type = (string) $request->get_param('type');
        if (in_array($type, $types, true)) {
            $types = [$type];
        }
        $offset = max(0, (int) $request->get_param('offset'));
        $limit = min(200, max(1, (int) ($request->get_param('limit') ?: 200)));
        $query = new WP_Query(['post_type' => $types, 'post_status' => 'publish', 'posts_per_page' => $limit, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC', 'lang' => '']);

        $rows = [];
        foreach ($query->posts as $post) {
            if (! current_user_can('edit_post', $post->ID)) {
                continue;
            }
            $seo = self::seo_values($post->ID);
            $rows[] = [
                'id' => $post->ID,
                'type' => $post->post_type,
                'name' => get_the_title($post),
                'link' => get_permalink($post),
                'lang' => function_exists('pll_get_post_language') ? (pll_get_post_language($post->ID) ?: null) : null,
                'seo_title' => $seo['title'],
                'has_description' => $seo['description'] !== '',
                'noindex' => $seo['noindex'],
            ];
        }
        $next = $offset + count($query->posts);

        return ['rows' => $rows, 'total' => (int) $query->found_posts, 'next_offset' => $next < (int) $query->found_posts ? $next : null];
    }

    // ── Changing ──

    /** Replace one exact piece of text that appears exactly once on the page. */
    public static function text(WP_REST_Request $request)
    {
        $post = self::post_or_error($request);
        if (is_wp_error($post)) {
            return $post;
        }
        $old = (string) $request->get_param('old');
        $new = (string) $request->get_param('new');
        if ($old === '' || $old === $new) {
            return new WP_Error('bad_text', 'Give the exact text to replace and a different new text.', ['status' => 422]);
        }
        $new = wp_kses_post($new);
        if (trim($new) === '') {
            // It could not be found again to put it back, and PHP stops with an error when it counts an empty text.
            return new WP_Error('empty_new', 'The new text is empty. To take something out, give it with the words before and after it as the old text, and the same words without it as the new text.', ['status' => 422]);
        }

        $places = [];
        foreach (['post_title', 'post_excerpt', 'post_content'] as $field) {
            $count = substr_count((string) $post->$field, $old);
            if ($count > 0) {
                $places[] = [$field, $count];
            }
        }
        $data = null;
        if (self::uses_elementor($post->ID)) {
            // The page shows the Elementor data; its post_content is only a copy.
            $places = array_values(array_filter($places, function ($p) {
                return $p[0] !== 'post_content';
            }));
            $data = json_decode((string) get_post_meta($post->ID, '_elementor_data', true), true);
            $count = is_array($data) ? self::count_in_elementor($data, $old) : 0;
            if ($count > 0) {
                $places[] = ['elementor', $count];
            }
        }
        $total = array_sum(array_column($places, 1));
        if ($total === 0) {
            return new WP_Error('not_found', 'That exact text is not on this page. Read the page again and copy the text exactly.', ['status' => 409]);
        }
        if ($total > 1) {
            return new WP_Error('not_unique', "That text appears {$total} times on this page. Give a longer piece so it appears only once.", ['status' => 409]);
        }

        // The new text must not be on the page already, or it could not be found again to put it back.
        $existing = 0;
        foreach (['post_title', 'post_excerpt'] as $field) {
            $existing += substr_count((string) $post->$field, $new);
        }
        $existing += is_array($data) ? self::count_in_elementor($data, $new) : substr_count((string) $post->post_content, $new);
        if ($existing > 0) {
            return new WP_Error('new_not_unique', 'The new text is already on this page, so the change could not be put back later. Give a longer piece of text.', ['status' => 409]);
        }

        $where = $places[0][0];
        if ($request->get_param('check_only')) {
            return ['done' => false, 'ok' => true, 'where' => $where];
        }
        if ($where === 'elementor') {
            $data = self::replace_in_elementor($data, $old, $new);
            $saved = false;
            // Elementor's own save, as in its editor: a revision, the page's CSS, its text copy and the cache purge.
            if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->documents)) {
                $document = \Elementor\Plugin::$instance->documents->get($post->ID);
                if ($document) {
                    $saved = (bool) $document->save(['elements' => $data]);
                }
            }
            if (! $saved) {
                update_post_meta($post->ID, '_elementor_data', wp_slash(wp_json_encode($data)));
                delete_post_meta($post->ID, '_elementor_element_cache');
                delete_post_meta($post->ID, '_elementor_css');
                clean_post_cache($post->ID);
                do_action('save_post', $post->ID, get_post($post->ID), true);
            }
        } else {
            $result = wp_update_post(wp_slash(['ID' => $post->ID, $where => str_replace($old, $new, (string) $post->$where)]), true);
            if (is_wp_error($result)) {
                return $result;
            }
        }

        return ['done' => true, 'where' => $where, 'new' => $new];
    }

    /** Rank Math title, description and focus keyword. Returns what was there before. */
    public static function seo(WP_REST_Request $request)
    {
        $post = self::post_or_error($request);
        if (is_wp_error($post)) {
            return $post;
        }
        $before = self::seo_values($post->ID);
        $map = ['title' => 'rank_math_title', 'description' => 'rank_math_description', 'focus' => 'rank_math_focus_keyword'];
        foreach ($map as $param => $meta) {
            $value = $request->get_param($param);
            if ($value === null) {
                continue;
            }
            $value = sanitize_text_field((string) $value);
            if ($value === '') {
                delete_post_meta($post->ID, $meta);
            } else {
                update_post_meta($post->ID, $meta, wp_slash($value));
            }
        }
        // Hide from Google (noindex) or show again (index); Rank Math's other robots
        // settings on the page (nofollow, noarchive…) are kept as they are.
        $noindex = $request->get_param('noindex');
        if ($noindex !== null) {
            $robots = get_post_meta($post->ID, 'rank_math_robots', true);
            $robots = array_values(array_diff(is_array($robots) ? $robots : [], ['index', 'noindex']));
            array_unshift($robots, rest_sanitize_boolean($noindex) ? 'noindex' : 'index');
            update_post_meta($post->ID, 'rank_math_robots', $robots);
        }
        clean_post_cache($post->ID);

        return ['done' => true, 'before' => $before, 'after' => self::seo_values($post->ID)];
    }

    public static function set_status(WP_REST_Request $request)
    {
        $post = self::post_or_error($request);
        if (is_wp_error($post)) {
            return $post;
        }
        $status = (string) $request->get_param('status');
        if (! in_array($status, ['publish', 'draft'], true)) {
            return new WP_Error('bad_status', 'Status must be publish or draft.', ['status' => 422]);
        }
        if ($status === 'publish' && ! current_user_can('publish_post', $post->ID)) {
            return new WP_Error('forbidden', 'This WordPress user may not publish it.', ['status' => 403]);
        }
        $before = $post->post_status;
        if (! in_array($before, ['publish', 'draft'], true)) {
            return new WP_Error('bad_status', 'It is "'.$before.'"; only a published page or a draft can be changed here. A person must do it.', ['status' => 422]);
        }
        $result = wp_update_post(['ID' => $post->ID, 'post_status' => $status], true);
        if (is_wp_error($result)) {
            return $result;
        }

        return ['done' => true, 'before' => $before, 'after' => $status, 'link' => get_permalink($post->ID)];
    }

    /** Prices of a simple product only; other kinds are set by a person. */
    public static function price(WP_REST_Request $request)
    {
        $post = self::post_or_error($request);
        if (is_wp_error($post)) {
            return $post;
        }
        if ($post->post_type !== 'product' || ! function_exists('wc_get_product')) {
            return new WP_Error('not_product', 'This is not a product.', ['status' => 422]);
        }
        $product = wc_get_product($post->ID);
        if (! $product || $product->get_type() !== 'simple') {
            return new WP_Error('not_simple', 'Only a simple product\'s price can be changed here; this one is "'.($product ? $product->get_type() : '?').'". A person must change it.', ['status' => 422]);
        }
        $before = ['regular_price' => $product->get_regular_price(), 'sale_price' => $product->get_sale_price()];
        foreach (['regular_price', 'sale_price'] as $key) {
            $value = $request->get_param($key);
            if ($value === null) {
                continue;
            }
            $value = trim((string) $value);
            if ($value !== '' && (! is_numeric($value) || (float) $value < 0)) {
                return new WP_Error('bad_price', 'Prices must be numbers of 0 or more.', ['status' => 422]);
            }
            $key === 'regular_price' ? $product->set_regular_price($value) : $product->set_sale_price($value);
        }
        $regular = (string) $product->get_regular_price();
        $sale = (string) $product->get_sale_price();
        if ($sale !== '' && $regular !== '' && (float) $sale >= (float) $regular) {
            return new WP_Error('bad_price', 'The sale price must be lower than the normal price.', ['status' => 422]);
        }
        $product->save();

        return ['done' => true, 'before' => $before, 'after' => ['regular_price' => $product->get_regular_price(), 'sale_price' => $product->get_sale_price()]];
    }

    /** A new blog post, always as a draft. */
    public static function draft(WP_REST_Request $request)
    {
        $title = sanitize_text_field((string) $request->get_param('title'));
        if ($title === '') {
            return new WP_Error('bad_title', 'A draft needs a title.', ['status' => 422]);
        }
        $id = wp_insert_post([
            'post_type' => 'post',
            'post_status' => 'draft',
            'post_title' => $title,
            'post_content' => wp_kses_post((string) $request->get_param('content')),
            'post_excerpt' => sanitize_textarea_field((string) $request->get_param('excerpt')),
        ], true);
        if (is_wp_error($id)) {
            return $id;
        }
        $lang = sanitize_key((string) $request->get_param('lang'));
        if ($lang !== '' && function_exists('pll_set_post_language')) {
            pll_set_post_language($id, $lang);
        }

        return ['done' => true, 'id' => $id, 'preview' => get_preview_post_link($id), 'edit' => get_edit_post_link($id, 'raw')];
    }

    // ── Helpers ──

    private static function post_or_error(WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        if (! $post || ! in_array($post->post_type, self::types(), true)) {
            return new WP_Error('not_found', 'No page, post, product or rental car with that id.', ['status' => 404]);
        }
        if (! current_user_can('edit_post', $post->ID)) {
            return new WP_Error('forbidden', 'This WordPress user may not edit it.', ['status' => 403]);
        }

        return $post;
    }

    private static function summary($post, array $front)
    {
        return [
            'id' => $post->ID,
            'type' => $post->post_type,
            'title' => get_the_title($post),
            'status' => $post->post_status,
            'link' => get_permalink($post),
            'lang' => function_exists('pll_get_post_language') ? (pll_get_post_language($post->ID) ?: null) : null,
            'front_page' => in_array((int) $post->ID, $front, true),
            'shop_page' => in_array((int) $post->ID, self::shop_pages(), true),
            'elementor' => self::uses_elementor($post->ID),
            'modified' => get_post_modified_time('c', true, $post),
        ];
    }

    /** The home page in every language. */
    private static function front_pages()
    {
        $front = (int) get_option('page_on_front');
        if ($front <= 0) {
            return [];
        }
        $ids = [$front];
        if (function_exists('pll_get_post_translations')) {
            $ids = array_merge($ids, array_values(pll_get_post_translations($front)));
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Shop, cart, checkout and account pages, where a mistake stops sales. */
    private static function shop_pages()
    {
        if (! function_exists('wc_get_page_id')) {
            return [];
        }
        $ids = [];
        foreach (['shop', 'cart', 'checkout', 'myaccount'] as $page) {
            $id = (int) wc_get_page_id($page);
            if ($id > 0) {
                $ids[] = $id;
                if (function_exists('pll_get_post_translations')) {
                    $ids = array_merge($ids, array_values(pll_get_post_translations($id)));
                }
            }
        }

        return array_map('intval', $ids);
    }

    private static function uses_elementor($id)
    {
        return get_post_meta($id, '_elementor_edit_mode', true) === 'builder' && get_post_meta($id, '_elementor_data', true) !== '';
    }

    private static function seo_values($id)
    {
        return [
            'title' => (string) get_post_meta($id, 'rank_math_title', true),
            'description' => (string) get_post_meta($id, 'rank_math_description', true),
            'focus' => (string) get_post_meta($id, 'rank_math_focus_keyword', true),
            'noindex' => in_array('noindex', (array) get_post_meta($id, 'rank_math_robots', true), true),
        ];
    }

    /** The kinds of item this site has, of the ones the office may touch. */
    private static function types()
    {
        return array_values(array_filter(self::TYPES, 'post_type_exists'));
    }

    /** The words on the page, each once, in page order and in full: a text cut short would read as the whole text. */
    private static function texts($post)
    {
        $texts = [];
        if (self::uses_elementor($post->ID)) {
            $data = json_decode((string) get_post_meta($post->ID, '_elementor_data', true), true);
            if (is_array($data)) {
                self::collect_elementor($data, $texts);
            }
        } elseif (trim((string) $post->post_content) !== '') {
            $texts[] = (string) $post->post_content;
        }

        return array_values(array_unique(array_filter(array_map('trim', $texts), 'strlen')));
    }

    /** Dynamic tags and global styles are not words on the page. */
    private static function skip($key)
    {
        return $key === '__dynamic__' || $key === '__globals__';
    }

    private static function is_text_key($key)
    {
        return in_array($key, self::TEXT_KEYS, true);
    }

    private static function collect_elementor(array $node, array &$texts)
    {
        foreach ($node as $key => $value) {
            if (self::skip($key)) {
                continue;
            }
            if (is_array($value)) {
                self::collect_elementor($value, $texts);
            } elseif (is_string($value) && ! is_int($key) && self::is_text_key($key)) {
                $texts[] = $value;
            }
        }
    }

    private static function count_in_elementor(array $node, $old)
    {
        $count = 0;
        foreach ($node as $key => $value) {
            if (self::skip($key)) {
                continue;
            }
            if (is_array($value)) {
                $count += self::count_in_elementor($value, $old);
            } elseif (is_string($value) && ! is_int($key) && self::is_text_key($key)) {
                $count += substr_count($value, $old);
            }
        }

        return $count;
    }

    private static function replace_in_elementor(array $node, $old, $new)
    {
        foreach ($node as $key => $value) {
            if (self::skip($key)) {
                continue;
            }
            if (is_array($value)) {
                $node[$key] = self::replace_in_elementor($value, $old, $new);
            } elseif (is_string($value) && ! is_int($key) && self::is_text_key($key)) {
                $node[$key] = str_replace($old, $new, $value);
            }
        }

        return $node;
    }
}

Wanaan_Office_IT::boot();
