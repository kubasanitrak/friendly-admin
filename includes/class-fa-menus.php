<?php
/**
 * Role-based main sidebar menu visibility + URL guard.
 */

if (!defined('ABSPATH')) {
    exit;
}

class FA_Menus {

    /** @var array<string, array{name:string,slug:string}> */
    private $menus = array();

    public function __construct() {
        // Capture after other plugins register menus; also used on settings screen.
        add_action('admin_menu', array($this, 'capture_and_filter'), 99999);
        add_action('admin_init', array($this, 'guard_url_access'), 1);
    }

    /**
     * Capture menu list for settings; filter for restricted users.
     */
    public function capture_and_filter() {
        $this->compile_menus();
        $this->persist_captured_menus();
        $this->apply_visibility();
    }

    private function compile_menus() {
        global $menu;

        $output = array();
        if (!is_array($menu)) {
            $this->menus = $output;
            return;
        }

        foreach ($menu as $item) {
            if (!isset($item[0], $item[2])) {
                continue;
            }
            // Separators.
            if ($item[0] === '' || strpos((string) $item[4], 'wp-menu-separator') !== false) {
                continue;
            }
            // Always keep Friendly Admin settings reachable for unrestricted / manage_options users —
            // still list it so it can be toggled for restricted roles.
            $name = wp_strip_all_tags($item[0]);
            $name = trim(preg_replace('/\d+$/', '', $name));
            $slug = remove_query_arg('return', $item[2]);

            $output[$slug] = array(
                'name' => $name !== '' ? $name : $slug,
                'slug' => $slug,
            );
        }

        $this->menus = $output;
    }

    /**
     * Store menu catalog for settings UI (when an unrestricted user loads admin).
     */
    private function persist_captured_menus() {
        if (!FA_Settings::is_unrestricted_user() && !current_user_can('manage_options')) {
            return;
        }

        // Prefer capturing on our settings screen so list is complete.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== FA_MENU_SLUG && !self::is_settings_request()) {
            // Still refresh occasionally when unrestricted user hits any admin page
            // if we have no catalog yet.
            $existing = FA_Settings::get('captured_menus', array());
            if (is_array($existing) && !empty($existing)) {
                return;
            }
        }

        $list = array_values($this->menus);
        FA_Settings::update(array('captured_menus' => $list));
    }

    /**
     * @return bool
     */
    private static function is_settings_request() {
        if (!is_admin()) {
            return false;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        return $page === FA_MENU_SLUG;
    }

    /**
     * @return array<string, array{name:string,slug:string}>
     */
    public function get_menus() {
        if (!empty($this->menus)) {
            return $this->menus;
        }
        $captured = FA_Settings::get('captured_menus', array());
        if (!is_array($captured)) {
            return array();
        }
        $out = array();
        foreach ($captured as $row) {
            if (!is_array($row) || empty($row['slug'])) {
                continue;
            }
            $slug = (string) $row['slug'];
            $out[$slug] = array(
                'name' => isset($row['name']) ? (string) $row['name'] : $slug,
                'slug' => $slug,
            );
        }
        return $out;
    }

    /**
     * Whether menu filtering applies to current user.
     *
     * @return bool
     */
    public function should_filter() {
        if (FA_Settings::is_unrestricted_user()) {
            return false;
        }

        $role = FA_Settings::primary_role();
        if ($role === '') {
            return false;
        }

        $visibility = FA_Settings::get('menu_visibility', array());
        if (!is_array($visibility) || !isset($visibility[$role]) || !is_array($visibility[$role])) {
            // No config for this role → do not filter (safe default).
            return false;
        }

        return true;
    }

    /**
     * Allowed main menu slugs for current user role.
     *
     * @return string[]|null null if not filtering
     */
    public function allowed_slugs() {
        if (!$this->should_filter()) {
            return null;
        }
        $role       = FA_Settings::primary_role();
        $visibility = FA_Settings::get('menu_visibility', array());
        $slugs      = isset($visibility[$role]) && is_array($visibility[$role])
            ? $visibility[$role]
            : array();
        return array_map(array('FA_Settings', 'sanitize_menu_slug'), $slugs);
    }

    private function apply_visibility() {
        $allowed = $this->allowed_slugs();
        if ($allowed === null) {
            return;
        }

        global $menu;
        if (!is_array($menu)) {
            return;
        }

        $allowed_lookup = array_fill_keys($allowed, true);

        foreach ($menu as $i => $item) {
            if (!isset($item[2])) {
                continue;
            }
            if ($item[0] === '' || (isset($item[4]) && strpos((string) $item[4], 'wp-menu-separator') !== false)) {
                continue;
            }
            $slug = remove_query_arg('return', $item[2]);
            if (!isset($allowed_lookup[$slug])) {
                unset($menu[$i]);
            }
        }
    }

    /**
     * Block direct URL access to hidden screens.
     */
    public function guard_url_access() {
        if (!is_admin() || wp_doing_ajax() || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }

        $allowed = $this->allowed_slugs();
        if ($allowed === null) {
            return;
        }

        // Always allow profile / form / AJAX endpoints that are not top-level menu items.
        $pagenow = isset($GLOBALS['pagenow']) ? (string) $GLOBALS['pagenow'] : '';
        $always  = array(
            'profile.php',
            'admin-ajax.php',
            'admin-post.php',
            'async-upload.php',
            'media-upload.php',
            'options.php',
            'load-scripts.php',
            'load-styles.php',
        );
        if (in_array($pagenow, $always, true)) {
            return;
        }

        // admin.php without ?page= is not a screen but an admin_action_* handler
        // (e.g. Duplicate Post's admin.php?action=duplicate_post_new_draft). Those run
        // after admin_init and do their own capability + nonce checks — let them through.
        if ($pagenow === 'admin.php' && empty($GLOBALS['plugin_page'])) {
            return;
        }

        $current_slug = $this->current_menu_slug();
        if ($current_slug === '') {
            return;
        }

        if (in_array($current_slug, $allowed, true)) {
            return;
        }

        // Submenu screens (media-new.php, plugin sub-pages, ...) inherit access from their parent menu.
        if ($this->is_submenu_of_allowed($current_slug, $allowed)) {
            return;
        }

        wp_safe_redirect($this->fallback_admin_url($allowed));
        exit;
    }

    /**
     * First safe admin URL from an allowlist of menu slugs.
     *
     * @param string[] $allowed
     * @return string
     */
    private function fallback_admin_url(array $allowed) {
        if (in_array('index.php', $allowed, true)) {
            return admin_url('index.php');
        }

        foreach ($allowed as $slug) {
            $slug = (string) $slug;
            if ($slug === '') {
                continue;
            }
            if (strpos($slug, '.php') !== false) {
                return admin_url($slug);
            }
            return admin_url('admin.php?page=' . rawurlencode($slug));
        }

        return admin_url('index.php');
    }

    /**
     * Best-effort current top-level menu slug for the request.
     *
     * @return string
     */
    private function current_menu_slug() {
        global $plugin_page, $pagenow, $typenow;

        if (!empty($plugin_page) && is_string($plugin_page)) {
            // Plugin pages are registered as parent slug or as page=slug under a parent.
            // Match against captured main menu slugs first.
            $menus = $this->get_menus();
            if (isset($menus[$plugin_page])) {
                return $plugin_page;
            }
            // Parent may be in $_GET['page'] for top-level add_menu_page.
            return $plugin_page;
        }

        if (empty($pagenow)) {
            return '';
        }

        if (in_array($pagenow, array('edit.php', 'post-new.php'), true)) {
            return $this->post_type_menu_slug(!empty($typenow) ? $typenow : 'post');
        }

        if ($pagenow === 'post.php') {
            // Links use ?post=ID, the classic editor saves with POST post_ID.
            $post_id = 0;
            if (!empty($_GET['post'])) {
                $post_id = absint($_GET['post']);
            } elseif (!empty($_POST['post_ID'])) {
                $post_id = absint($_POST['post_ID']);
            }
            $post_type = $post_id ? get_post_type($post_id) : '';
            return $this->post_type_menu_slug($post_type ? $post_type : 'post');
        }

        if ($pagenow === 'revision.php' && !empty($_REQUEST['revision'])) {
            $post_type = get_post_type(wp_get_post_parent_id(absint($_REQUEST['revision'])));
            return $this->post_type_menu_slug($post_type ? $post_type : 'post');
        }

        // Detail screens that are not listed in any submenu.
        $parents = array(
            'comment.php'   => 'edit-comments.php',
            'user-edit.php' => 'users.php',
        );
        if (isset($parents[$pagenow])) {
            return $parents[$pagenow];
        }

        return (string) $pagenow;
    }

    /**
     * Main menu slug that lists a post type.
     *
     * @param string $post_type
     * @return string
     */
    private function post_type_menu_slug($post_type) {
        if ($post_type === 'post') {
            return 'edit.php';
        }
        if ($post_type === 'attachment') {
            return 'upload.php';
        }
        return 'edit.php?post_type=' . $post_type;
    }

    /**
     * Whether the current screen belongs to one of the allowed main menus.
     *
     * @param string   $current_slug
     * @param string[] $allowed
     * @return bool
     */
    private function is_submenu_of_allowed($current_slug, array $allowed) {
        global $submenu, $plugin_page, $pagenow, $typenow;

        // Term screens: decide by the post types the taxonomy is attached to.
        if (empty($plugin_page) && in_array($pagenow, array('edit-tags.php', 'term.php'), true)) {
            $taxonomy = isset($_REQUEST['taxonomy']) ? get_taxonomy(sanitize_key(wp_unslash($_REQUEST['taxonomy']))) : false;
            if (!$taxonomy) {
                return false;
            }
            $post_types = (array) $taxonomy->object_type;
            if (!empty($typenow)) {
                $post_types = array_intersect($post_types, array($typenow));
            }
            foreach ($post_types as $post_type) {
                if (in_array($this->post_type_menu_slug($post_type), $allowed, true)) {
                    return true;
                }
            }
            return false;
        }

        foreach ($allowed as $parent) {
            if (empty($submenu[$parent]) || !is_array($submenu[$parent])) {
                continue;
            }
            foreach ($submenu[$parent] as $item) {
                if (!isset($item[2])) {
                    continue;
                }
                $slug = remove_query_arg('return', html_entity_decode((string) $item[2], ENT_QUOTES));
                if ($slug === $current_slug) {
                    return true;
                }
                if (!empty($plugin_page)) {
                    continue;
                }

                // Same file, and every query arg in the menu link is present in the request.
                $parts = explode('?', $slug, 2);
                if ($parts[0] !== $pagenow || !isset($parts[1])) {
                    continue;
                }
                wp_parse_str($parts[1], $args);
                $matches = true;
                foreach ($args as $key => $value) {
                    if (!isset($_GET[$key]) || wp_unslash($_GET[$key]) !== $value) {
                        $matches = false;
                        break;
                    }
                }
                if ($matches) {
                    return true;
                }
            }
        }

        return false;
    }
}
