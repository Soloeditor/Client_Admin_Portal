<?php
/**
 * Plugin Name: Client Admin Portal
 * Description: Provides a client-facing dashboard for managing WooCommerce orders, customers, products, and advertising campaigns.
 * Version: 1.0.0
 * Author: SoloEditor
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Client_Admin_Portal')) {
    class Client_Admin_Portal {
        const ROLE = 'client_manager';
        const CAPABILITY = 'manage_client_dashboard';
        const CPT = 'cap_campaign';
        const MAX_IMAGES = 5;
        const MAX_IMAGE_SIZE = 512000; // 500KB

        /**
         * Flag to determine if Swiper assets should be enqueued.
         *
         * @var bool
         */
        protected $load_swiper = false;

        public function __construct() {
            register_activation_hook(__FILE__, array($this, 'activate'));
            register_deactivation_hook(__FILE__, array($this, 'deactivate'));

            add_action('plugins_loaded', array($this, 'check_dependencies'));
            add_action('init', array($this, 'register_post_type'));
            add_action('template_redirect', array($this, 'maybe_handle_click'));
            add_filter('query_vars', array($this, 'register_query_vars'));

            add_action('add_meta_boxes', array($this, 'register_meta_boxes'));
            add_action('save_post_' . self::CPT, array($this, 'save_campaign_meta'));
            add_filter('manage_' . self::CPT . '_posts_columns', array($this, 'campaign_columns'));
            add_action('manage_' . self::CPT . '_posts_custom_column', array($this, 'campaign_custom_column'), 10, 2);

            add_shortcode('client_ads', array($this, 'render_ads_shortcode'));

            add_action('admin_menu', array($this, 'register_admin_menu'));
            add_action('admin_init', array($this, 'handle_product_actions'));
            add_action('admin_init', array($this, 'maybe_export_orders'));
            add_action('admin_head', array($this, 'hide_menus_for_client_manager'));

            add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
            add_action('wp_enqueue_scripts', array($this, 'register_frontend_assets'));
            add_action('wp_footer', array($this, 'maybe_print_swiper_init'));
        }

        public function activate() {
            $capabilities = array(
                'read' => true,
                'edit_posts' => false,
                'delete_posts' => false,
                'manage_woocommerce' => true,
                'view_woocommerce_reports' => true,
                'read_private_products' => true,
                'edit_products' => true,
                'publish_products' => true,
                'delete_products' => true,
                'edit_published_products' => true,
                'delete_published_products' => true,
                'edit_shop_orders' => true,
                'read_shop_order' => true,
                'edit_shop_orders' => true,
                'delete_shop_orders' => false,
                'manage_product_terms' => true,
                self::CAPABILITY => true,
            );

            add_role(self::ROLE, __('Client Manager', 'client-admin-portal'), $capabilities);

            $admin = get_role('administrator');
            if ($admin && !$admin->has_cap(self::CAPABILITY)) {
                $admin->add_cap(self::CAPABILITY);
            }
        }

        public function deactivate() {
            $role = get_role(self::ROLE);
            if ($role) {
                $role->remove_cap(self::CAPABILITY);
            }

            $admin = get_role('administrator');
            if ($admin && $admin->has_cap(self::CAPABILITY)) {
                $admin->remove_cap(self::CAPABILITY);
            }
        }

        public function check_dependencies() {
            if (!class_exists('WooCommerce')) {
                add_action('admin_notices', function () {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Client Admin Portal requires WooCommerce to be active.', 'client-admin-portal') . '</p></div>';
                });
            }
        }

        public function register_post_type() {
            $labels = array(
                'name' => __('Ad Campaigns', 'client-admin-portal'),
                'singular_name' => __('Ad Campaign', 'client-admin-portal'),
                'add_new' => __('Add New', 'client-admin-portal'),
                'add_new_item' => __('Add New Campaign', 'client-admin-portal'),
                'edit_item' => __('Edit Campaign', 'client-admin-portal'),
                'new_item' => __('New Campaign', 'client-admin-portal'),
                'view_item' => __('View Campaign', 'client-admin-portal'),
                'search_items' => __('Search Campaigns', 'client-admin-portal'),
                'not_found' => __('No campaigns found', 'client-admin-portal'),
                'not_found_in_trash' => __('No campaigns found in Trash', 'client-admin-portal'),
                'menu_name' => __('Ad Campaigns', 'client-admin-portal'),
            );

            $args = array(
                'labels' => $labels,
                'public' => false,
                'show_ui' => current_user_can(self::CAPABILITY),
                'show_in_menu' => false,
                'supports' => array('title'),
                'capability_type' => 'post',
                'map_meta_cap' => true,
            );

            register_post_type(self::CPT, $args);
        }

        public function register_query_vars($vars) {
            $vars[] = 'cap_campaign_click';
            return $vars;
        }

        public function maybe_handle_click() {
            if (!get_query_var('cap_campaign_click')) {
                return;
            }

            $campaign_id = absint(get_query_var('cap_campaign_click'));
            if (!$campaign_id) {
                return;
            }

            $campaign = get_post($campaign_id);
            if (!$campaign || $campaign->post_type !== self::CPT) {
                return;
            }

            $link = get_post_meta($campaign_id, '_cap_campaign_link', true);
            if (!$link) {
                return;
            }

            $clicks = (int) get_post_meta($campaign_id, '_cap_campaign_clicks', true);
            update_post_meta($campaign_id, '_cap_campaign_clicks', $clicks + 1);

            wp_safe_redirect($link);
            exit;
        }

        public function register_meta_boxes() {
            add_meta_box(
                'cap_campaign_details',
                __('Campaign Details', 'client-admin-portal'),
                array($this, 'render_campaign_details_metabox'),
                self::CPT,
                'normal',
                'default'
            );

            add_meta_box(
                'cap_campaign_images',
                __('Campaign Images', 'client-admin-portal'),
                array($this, 'render_campaign_images_metabox'),
                self::CPT,
                'normal',
                'default'
            );
        }

        public function render_campaign_details_metabox($post) {
            wp_nonce_field('cap_save_campaign', 'cap_campaign_nonce');
            $link = get_post_meta($post->ID, '_cap_campaign_link', true);
            $enabled = get_post_meta($post->ID, '_cap_campaign_enabled', true);
            $start = get_post_meta($post->ID, '_cap_campaign_start', true);
            $end = get_post_meta($post->ID, '_cap_campaign_end', true);
            $views = (int) get_post_meta($post->ID, '_cap_campaign_views', true);
            $clicks = (int) get_post_meta($post->ID, '_cap_campaign_clicks', true);
            ?>
            <p>
                <label for="cap_campaign_link"><?php esc_html_e('Campaign Link (optional)', 'client-admin-portal'); ?></label>
                <input type="url" class="widefat" name="cap_campaign_link" id="cap_campaign_link" value="<?php echo esc_attr($link); ?>" />
            </p>
            <p>
                <label>
                    <input type="checkbox" name="cap_campaign_enabled" value="1" <?php checked($enabled, '1'); ?> />
                    <?php esc_html_e('Enabled', 'client-admin-portal'); ?>
                </label>
            </p>
            <p>
                <label for="cap_campaign_start"><?php esc_html_e('Start Date (optional)', 'client-admin-portal'); ?></label>
                <input type="date" name="cap_campaign_start" id="cap_campaign_start" value="<?php echo esc_attr($start); ?>" />
            </p>
            <p>
                <label for="cap_campaign_end"><?php esc_html_e('End Date (optional)', 'client-admin-portal'); ?></label>
                <input type="date" name="cap_campaign_end" id="cap_campaign_end" value="<?php echo esc_attr($end); ?>" />
            </p>
            <p>
                <strong><?php esc_html_e('Analytics', 'client-admin-portal'); ?>:</strong><br />
                <?php printf(esc_html__('Views: %d | Clicks: %d', 'client-admin-portal'), $views, $clicks); ?>
            </p>
            <?php
        }

        public function render_campaign_images_metabox($post) {
            $images = (array) get_post_meta($post->ID, '_cap_campaign_images', true);
            if (!is_array($images)) {
                $images = array();
            }
            $images = array_filter(array_map('absint', $images));
            ?>
            <p><?php esc_html_e('Upload up to 5 images. Existing images can be removed using the checkboxes below.', 'client-admin-portal'); ?></p>
            <?php if (!empty($images)) : ?>
                <ul>
                    <?php foreach ($images as $image_id) :
                        $thumb = wp_get_attachment_image($image_id, array(100, 100));
                        ?>
                        <li style="margin-bottom:10px;">
                            <?php echo $thumb ? $thumb : esc_html__('Image', 'client-admin-portal'); ?>
                            <label style="margin-left:10px;">
                                <input type="checkbox" name="cap_remove_images[]" value="<?php echo esc_attr($image_id); ?>" />
                                <?php esc_html_e('Remove', 'client-admin-portal'); ?>
                            </label>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p>
                <input type="file" name="cap_campaign_images[]" multiple accept="image/*" />
            </p>
            <?php
        }

        public function save_campaign_meta($post_id) {
            if (!isset($_POST['cap_campaign_nonce']) || !wp_verify_nonce($_POST['cap_campaign_nonce'], 'cap_save_campaign')) {
                return;
            }

            if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                return;
            }

            if (!current_user_can('edit_post', $post_id)) {
                return;
            }

            $link = isset($_POST['cap_campaign_link']) ? esc_url_raw($_POST['cap_campaign_link']) : '';
            update_post_meta($post_id, '_cap_campaign_link', $link);

            $enabled = isset($_POST['cap_campaign_enabled']) ? '1' : '0';
            update_post_meta($post_id, '_cap_campaign_enabled', $enabled);

            $start = isset($_POST['cap_campaign_start']) ? sanitize_text_field($_POST['cap_campaign_start']) : '';
            $end = isset($_POST['cap_campaign_end']) ? sanitize_text_field($_POST['cap_campaign_end']) : '';
            update_post_meta($post_id, '_cap_campaign_start', $start);
            update_post_meta($post_id, '_cap_campaign_end', $end);

            $existing_images = (array) get_post_meta($post_id, '_cap_campaign_images', true);
            if (!is_array($existing_images)) {
                $existing_images = array();
            }
            $existing_images = array_filter(array_map('absint', $existing_images));

            if (!empty($_POST['cap_remove_images'])) {
                $to_remove = array_map('absint', (array) $_POST['cap_remove_images']);
                $existing_images = array_diff($existing_images, $to_remove);
            }

            $uploaded = array();
            if (!empty($_FILES['cap_campaign_images']) && !empty($_FILES['cap_campaign_images']['name'][0])) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/media.php';
                require_once ABSPATH . 'wp-admin/includes/image.php';

                $files = $_FILES['cap_campaign_images'];
                $count_existing = count($existing_images);
                $total_allowed = self::MAX_IMAGES - $count_existing;
                $uploaded_count = 0;

                foreach ($files['name'] as $index => $name) {
                    if ($uploaded_count >= $total_allowed) {
                        break;
                    }
                    if (empty($name)) {
                        continue;
                    }

                    $file = array(
                        'name' => $files['name'][$index],
                        'type' => $files['type'][$index],
                        'tmp_name' => $files['tmp_name'][$index],
                        'error' => $files['error'][$index],
                        'size' => $files['size'][$index],
                    );

                    if ($file['error'] !== UPLOAD_ERR_OK) {
                        continue;
                    }

                    if ($file['size'] > self::MAX_IMAGE_SIZE) {
                        continue;
                    }

                    $check = wp_check_filetype_and_ext($file['tmp_name'], $file['name']);
                    if (!$check['type'] || strpos($check['type'], 'image/') !== 0) {
                        continue;
                    }

                    $_FILES['cap_single_campaign_image'] = $file;
                    $attachment_id = media_handle_upload('cap_single_campaign_image', $post_id);
                    unset($_FILES['cap_single_campaign_image']);

                    if (!is_wp_error($attachment_id)) {
                        $uploaded[] = $attachment_id;
                        $uploaded_count++;
                    }
                }
            }

            $images = array_slice(array_merge($existing_images, $uploaded), 0, self::MAX_IMAGES);
            update_post_meta($post_id, '_cap_campaign_images', $images);
        }

        public function campaign_columns($columns) {
            $columns['views'] = __('Views', 'client-admin-portal');
            $columns['clicks'] = __('Clicks', 'client-admin-portal');
            $columns['enabled'] = __('Enabled', 'client-admin-portal');
            return $columns;
        }

        public function campaign_custom_column($column, $post_id) {
            if ($column === 'views') {
                echo (int) get_post_meta($post_id, '_cap_campaign_views', true);
            }
            if ($column === 'clicks') {
                echo (int) get_post_meta($post_id, '_cap_campaign_clicks', true);
            }
            if ($column === 'enabled') {
                $enabled = get_post_meta($post_id, '_cap_campaign_enabled', true);
                echo $enabled === '1' ? esc_html__('Yes', 'client-admin-portal') : esc_html__('No', 'client-admin-portal');
            }
        }

        public function enqueue_admin_assets($hook) {
            if (strpos($hook, 'client-admin-portal') === false) {
                return;
            }

            wp_enqueue_style('client-admin-portal-admin', plugin_dir_url(__FILE__) . 'css/admin.css', array(), '1.0.0');
        }

        public function register_frontend_assets() {
            wp_register_style('cap-swiper', 'https://cdn.jsdelivr.net/npm/swiper@10/swiper-bundle.min.css', array(), '10.0.0');
            wp_register_script('cap-swiper', 'https://cdn.jsdelivr.net/npm/swiper@10/swiper-bundle.min.js', array(), '10.0.0', true);
        }

        public function maybe_print_swiper_init() {
            if (!$this->load_swiper) {
                return;
            }
            ?>
            <script type="text/javascript">
                document.addEventListener('DOMContentLoaded', function () {
                    document.querySelectorAll('.cap-swiper-container').forEach(function (container) {
                        new Swiper(container, {
                            loop: true,
                            pagination: {
                                el: container.querySelector('.swiper-pagination'),
                                clickable: true
                            },
                            navigation: {
                                nextEl: container.querySelector('.swiper-button-next'),
                                prevEl: container.querySelector('.swiper-button-prev')
                            }
                        });
                    });
                });
            </script>
            <?php
        }

        protected function is_campaign_active($campaign_id) {
            $enabled = get_post_meta($campaign_id, '_cap_campaign_enabled', true);
            if ($enabled !== '1') {
                return false;
            }

            $start = get_post_meta($campaign_id, '_cap_campaign_start', true);
            $end = get_post_meta($campaign_id, '_cap_campaign_end', true);

            $now = current_time('timestamp');
            if ($start) {
                $start_time = strtotime($start . ' 00:00:00');
                if ($start_time && $now < $start_time) {
                    return false;
                }
            }

            if ($end) {
                $end_time = strtotime($end . ' 23:59:59');
                if ($end_time && $now > $end_time) {
                    return false;
                }
            }

            return true;
        }

        public function render_ads_shortcode($atts) {
            $atts = shortcode_atts(array('id' => ''), $atts, 'client_ads');
            $identifier = $atts['id'];
            if (!$identifier) {
                return '';
            }

            $campaign = null;
            if (is_numeric($identifier)) {
                $campaign = get_post((int) $identifier);
            } else {
                $campaign = get_page_by_path(sanitize_title_for_query($identifier), OBJECT, self::CPT);
            }

            if (!$campaign || $campaign->post_type !== self::CPT || !$this->is_campaign_active($campaign->ID)) {
                return '';
            }

            $images = (array) get_post_meta($campaign->ID, '_cap_campaign_images', true);
            if (!is_array($images)) {
                $images = array();
            }
            $images = array_filter(array_map('absint', $images));
            if (empty($images)) {
                return '';
            }

            $link = get_post_meta($campaign->ID, '_cap_campaign_link', true);

            $views = (int) get_post_meta($campaign->ID, '_cap_campaign_views', true);
            update_post_meta($campaign->ID, '_cap_campaign_views', $views + 1);

            ob_start();

            if (count($images) > 1) {
                $this->load_swiper = true;
                wp_enqueue_style('cap-swiper');
                wp_enqueue_script('cap-swiper');
                ?>
                <div class="cap-swiper-container swiper">
                    <div class="swiper-wrapper">
                        <?php foreach ($images as $image_id) : ?>
                            <div class="swiper-slide cap-campaign-slide">
                                <?php echo $this->render_campaign_image($image_id, $link, $campaign->ID); ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="swiper-pagination"></div>
                    <div class="swiper-button-prev"></div>
                    <div class="swiper-button-next"></div>
                </div>
                <?php
            } else {
                foreach ($images as $image_id) {
                    echo '<div class="cap-campaign-single">' . $this->render_campaign_image($image_id, $link, $campaign->ID) . '</div>';
                }
            }

            return ob_get_clean();
        }

        protected function render_campaign_image($image_id, $link, $campaign_id) {
            $image_html = wp_get_attachment_image($image_id, 'large', false, array('class' => 'cap-campaign-image'));
            if (!$image_html) {
                return '';
            }

            if ($link) {
                $redirect = add_query_arg('cap_campaign_click', $campaign_id, home_url('/'));
                return '<a class="cap-campaign-link" href="' . esc_url($redirect) . '">' . $image_html . '</a>';
            }

            return $image_html;
        }

        public function register_admin_menu() {
            if (!current_user_can(self::CAPABILITY)) {
                return;
            }

            add_menu_page(
                __('Client Dashboard', 'client-admin-portal'),
                __('Client Dashboard', 'client-admin-portal'),
                self::CAPABILITY,
                'client-admin-portal',
                array($this, 'render_orders_page'),
                'dashicons-chart-line',
                2
            );

            add_submenu_page(
                'client-admin-portal',
                __('Orders', 'client-admin-portal'),
                __('Orders', 'client-admin-portal'),
                self::CAPABILITY,
                'client-admin-portal',
                array($this, 'render_orders_page')
            );

            add_submenu_page(
                'client-admin-portal',
                __('Customers', 'client-admin-portal'),
                __('Customers', 'client-admin-portal'),
                self::CAPABILITY,
                'client-admin-portal-customers',
                array($this, 'render_customers_page')
            );

            add_submenu_page(
                'client-admin-portal',
                __('Products', 'client-admin-portal'),
                __('Products', 'client-admin-portal'),
                self::CAPABILITY,
                'client-admin-portal-products',
                array($this, 'render_products_page')
            );

            add_submenu_page(
                'client-admin-portal',
                __('Ad Management', 'client-admin-portal'),
                __('Ad Management', 'client-admin-portal'),
                self::CAPABILITY,
                'client-admin-portal-ads',
                array($this, 'render_ads_page')
            );
        }

        public function hide_menus_for_client_manager() {
            if (!current_user_can(self::CAPABILITY)) {
                return;
            }

            $user = wp_get_current_user();
            if (!$user || !in_array(self::ROLE, (array) $user->roles, true)) {
                return;
            }

            global $menu, $submenu;
            $allowed = array('client-admin-portal', 'profile.php');
            foreach ($menu as $key => $item) {
                if (!in_array($item[2], $allowed, true)) {
                    remove_menu_page($item[2]);
                }
            }

            if (isset($submenu) && is_array($submenu)) {
                foreach ($submenu as $parent => $items) {
                    if ($parent !== 'client-admin-portal') {
                        unset($submenu[$parent]);
                    }
                }
            }
        }

        public function render_orders_page() {
            if (!class_exists('WC_Order_Query')) {
                echo '<div class="wrap"><h1>' . esc_html__('WooCommerce is required.', 'client-admin-portal') . '</h1></div>';
                return;
            }

            $orders = wc_get_orders(array(
                'limit' => 20,
                'orderby' => 'date',
                'order' => 'DESC',
            ));

            $export_url = wp_nonce_url(add_query_arg(array('cap_export_orders' => 1)), 'cap_export_orders');
            ?>
            <div class="wrap cap-dashboard">
                <h1><?php esc_html_e('Orders', 'client-admin-portal'); ?></h1>
                <p><a class="button button-primary" href="<?php echo esc_url($export_url); ?>"><?php esc_html_e('Export CSV', 'client-admin-portal'); ?></a></p>
                <table class="widefat fixed">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Order ID', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Customer', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Total', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Status', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Date', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('View', 'client-admin-portal'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($orders)) : ?>
                            <tr><td colspan="6"><?php esc_html_e('No orders found.', 'client-admin-portal'); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ($orders as $order) : ?>
                                <tr>
                                    <td><?php echo esc_html($order->get_order_number()); ?></td>
                                    <td><?php echo esc_html($order->get_formatted_billing_full_name()); ?></td>
                                    <td><?php echo wp_kses_post($order->get_formatted_order_total()); ?></td>
                                    <td><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></td>
                                    <td><?php echo esc_html($order->get_date_created() ? $order->get_date_created()->date_i18n(get_option('date_format') . ' ' . get_option('time_format')) : ''); ?></td>
                                    <td><a href="<?php echo esc_url(admin_url('post.php?post=' . $order->get_id() . '&action=edit')); ?>" target="_blank"><?php esc_html_e('Details', 'client-admin-portal'); ?></a></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
        }

        public function maybe_export_orders() {
            if (!isset($_GET['cap_export_orders']) || !current_user_can(self::CAPABILITY)) {
                return;
            }

            if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'cap_export_orders')) {
                wp_die(__('You are not allowed to export orders.', 'client-admin-portal'));
            }

            if (!class_exists('WC_Order_Query')) {
                wp_die(__('WooCommerce is required to export orders.', 'client-admin-portal'));
            }

            $orders = wc_get_orders(array(
                'limit' => -1,
                'orderby' => 'date',
                'order' => 'DESC',
            ));

            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="orders.csv"');

            $output = fopen('php://output', 'w');
            fputcsv($output, array('Order ID', 'Customer', 'Email', 'Total', 'Status', 'Date'));
            foreach ($orders as $order) {
                fputcsv($output, array(
                    $order->get_order_number(),
                    $order->get_formatted_billing_full_name(),
                    $order->get_billing_email(),
                    html_entity_decode(strip_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8'),
                    wc_get_order_status_name($order->get_status()),
                    $order->get_date_created() ? $order->get_date_created()->date_i18n('Y-m-d H:i:s') : '',
                ));
            }
            fclose($output);
            exit;
        }

        public function render_customers_page() {
            if (!class_exists('WC_Customer_Query')) {
                echo '<div class="wrap"><h1>' . esc_html__('WooCommerce is required.', 'client-admin-portal') . '</h1></div>';
                return;
            }

            $query = new WC_Customer_Query(array(
                'limit' => 50,
                'orderby' => 'registered',
                'order' => 'DESC',
            ));
            $customers = $query->get_customers();
            ?>
            <div class="wrap cap-dashboard">
                <h1><?php esc_html_e('Customers', 'client-admin-portal'); ?></h1>
                <table class="widefat fixed">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Name', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Email', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Total Orders', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Total Spent', 'client-admin-portal'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($customers)) : ?>
                            <tr><td colspan="4"><?php esc_html_e('No customers found.', 'client-admin-portal'); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ($customers as $customer) :
                                $data = new WC_Customer($customer['id']);
                                ?>
                                <tr>
                                    <td><?php echo esc_html($data->get_first_name() . ' ' . $data->get_last_name()); ?></td>
                                    <td><?php echo esc_html($data->get_email()); ?></td>
                                    <td><?php echo esc_html($data->get_order_count()); ?></td>
                                    <td><?php echo wp_kses_post(wc_price($data->get_total_spent())); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
        }

        public function render_products_page() {
            if (!class_exists('WC_Product')) {
                echo '<div class="wrap"><h1>' . esc_html__('WooCommerce is required.', 'client-admin-portal') . '</h1></div>';
                return;
            }

            $products = wc_get_products(array(
                'limit' => 20,
                'orderby' => 'date',
                'order' => 'DESC',
                'status' => array('publish', 'draft', 'pending'),
            ));

            $categories = get_terms(array(
                'taxonomy' => 'product_cat',
                'hide_empty' => false,
            ));

            $edit_id = isset($_GET['product_id']) ? absint($_GET['product_id']) : 0;
            $editing_product = $edit_id ? wc_get_product($edit_id) : null;
            ?>
            <div class="wrap cap-dashboard">
                <h1><?php esc_html_e('Products', 'client-admin-portal'); ?></h1>
                <?php $this->render_notices(); ?>
                <div class="cap-product-columns">
                    <div class="cap-product-column">
                        <h2><?php echo $editing_product ? esc_html__('Edit Product', 'client-admin-portal') : esc_html__('Add Product', 'client-admin-portal'); ?></h2>
                        <form method="post">
                            <?php wp_nonce_field('cap_save_product', 'cap_product_nonce'); ?>
                            <input type="hidden" name="cap_action" value="<?php echo $editing_product ? 'update_product' : 'create_product'; ?>" />
                            <?php if ($editing_product) : ?>
                                <input type="hidden" name="product_id" value="<?php echo esc_attr($editing_product->get_id()); ?>" />
                            <?php endif; ?>
                            <p>
                                <label for="cap_product_name"><?php esc_html_e('Name', 'client-admin-portal'); ?></label>
                                <input type="text" class="widefat" name="cap_product_name" id="cap_product_name" value="<?php echo esc_attr($editing_product ? $editing_product->get_name() : ''); ?>" required />
                            </p>
                            <p>
                                <label for="cap_product_regular_price"><?php esc_html_e('Regular Price', 'client-admin-portal'); ?></label>
                                <input type="number" step="0.01" min="0" class="widefat" name="cap_product_regular_price" id="cap_product_regular_price" value="<?php echo esc_attr($editing_product ? $editing_product->get_regular_price() : ''); ?>" required />
                            </p>
                            <p>
                                <label for="cap_product_sale_price"><?php esc_html_e('Sale Price (optional)', 'client-admin-portal'); ?></label>
                                <input type="number" step="0.01" min="0" class="widefat" name="cap_product_sale_price" id="cap_product_sale_price" value="<?php echo esc_attr($editing_product ? $editing_product->get_sale_price() : ''); ?>" />
                            </p>
                            <p>
                                <label for="cap_product_short_description"><?php esc_html_e('Short Description', 'client-admin-portal'); ?></label>
                                <textarea class="widefat" name="cap_product_short_description" id="cap_product_short_description" rows="4"><?php echo esc_textarea($editing_product ? $editing_product->get_short_description() : ''); ?></textarea>
                            </p>
                            <p>
                                <strong><?php esc_html_e('Categories', 'client-admin-portal'); ?></strong><br />
                                <?php foreach ($categories as $category) :
                                    $checked = $editing_product ? has_term($category->term_id, 'product_cat', $editing_product->get_id()) : false;
                                    ?>
                                    <label style="display:block;margin-bottom:4px;">
                                        <input type="checkbox" name="cap_product_categories[]" value="<?php echo esc_attr($category->term_id); ?>" <?php checked($checked); ?> />
                                        <?php echo esc_html($category->name); ?>
                                    </label>
                                <?php endforeach; ?>
                            </p>
                            <p>
                                <button type="submit" class="button button-primary"><?php echo $editing_product ? esc_html__('Update Product', 'client-admin-portal') : esc_html__('Create Product', 'client-admin-portal'); ?></button>
                            </p>
                        </form>
                    </div>
                    <div class="cap-product-column">
                        <h2><?php esc_html_e('Existing Products', 'client-admin-portal'); ?></h2>
                        <table class="widefat fixed">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Name', 'client-admin-portal'); ?></th>
                                    <th><?php esc_html_e('Price', 'client-admin-portal'); ?></th>
                                    <th><?php esc_html_e('Status', 'client-admin-portal'); ?></th>
                                    <th><?php esc_html_e('Actions', 'client-admin-portal'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($products)) : ?>
                                    <tr><td colspan="4"><?php esc_html_e('No products found.', 'client-admin-portal'); ?></td></tr>
                                <?php else : ?>
                                    <?php foreach ($products as $product) : ?>
                                        <tr>
                                            <td><?php echo esc_html($product->get_name()); ?></td>
                                            <td><?php echo wp_kses_post($product->get_price_html()); ?></td>
                                            <td><?php echo esc_html(wc_get_product_status_name($product->get_status())); ?></td>
                                            <td>
                                                <a href="<?php echo esc_url(add_query_arg(array('product_id' => $product->get_id()))); ?>"><?php esc_html_e('Edit', 'client-admin-portal'); ?></a> |
                                                <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(array('cap_action' => 'trash_product', 'product_id' => $product->get_id())), 'cap_trash_product')); ?>" onclick="return confirm('<?php esc_attr_e('Are you sure you want to move this product to trash?', 'client-admin-portal'); ?>');"><?php esc_html_e('Trash', 'client-admin-portal'); ?></a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php
        }

        protected function render_notices() {
            if (!empty($_REQUEST['cap_message'])) {
                echo '<div class="notice notice-success"><p>' . esc_html($_REQUEST['cap_message']) . '</p></div>';
            }
            if (!empty($_REQUEST['cap_error'])) {
                echo '<div class="notice notice-error"><p>' . esc_html($_REQUEST['cap_error']) . '</p></div>';
            }
        }

        public function handle_product_actions() {
            if (!current_user_can(self::CAPABILITY)) {
                return;
            }

            if (!empty($_POST['cap_action']) && isset($_POST['cap_product_nonce']) && wp_verify_nonce($_POST['cap_product_nonce'], 'cap_save_product')) {
                if ($_POST['cap_action'] === 'create_product') {
                    $this->create_product();
                } elseif ($_POST['cap_action'] === 'update_product') {
                    $this->update_product();
                }
            }

            if (isset($_GET['cap_action']) && $_GET['cap_action'] === 'trash_product') {
                $this->trash_product();
            }
        }

        protected function create_product() {
            $name = sanitize_text_field($_POST['cap_product_name']);
            $regular_price = wc_format_decimal($_POST['cap_product_regular_price']);
            $sale_price = isset($_POST['cap_product_sale_price']) && $_POST['cap_product_sale_price'] !== '' ? wc_format_decimal($_POST['cap_product_sale_price']) : '';
            $short_description = wp_kses_post($_POST['cap_product_short_description']);
            $categories = isset($_POST['cap_product_categories']) ? array_map('absint', (array) $_POST['cap_product_categories']) : array();

            $product_id = wp_insert_post(array(
                'post_title' => $name,
                'post_content' => '',
                'post_status' => 'publish',
                'post_type' => 'product',
            ));

            if (is_wp_error($product_id)) {
                $this->redirect_with_message('client-admin-portal-products', __('Unable to create product.', 'client-admin-portal'), true);
            }

            update_post_meta($product_id, '_regular_price', $regular_price);
            update_post_meta($product_id, '_price', $sale_price !== '' ? $sale_price : $regular_price);
            update_post_meta($product_id, '_sale_price', $sale_price);
            wp_set_object_terms($product_id, $categories, 'product_cat');
            wp_set_object_terms($product_id, 'simple', 'product_type');

            $product = wc_get_product($product_id);
            if ($product) {
                $product->set_short_description($short_description);
                $product->save();
            }

            $this->redirect_with_message('client-admin-portal-products', __('Product created successfully.', 'client-admin-portal'));
        }

        protected function update_product() {
            $product_id = absint($_POST['product_id']);
            if (!$product_id) {
                $this->redirect_with_message('client-admin-portal-products', __('Invalid product.', 'client-admin-portal'), true);
            }

            $product = wc_get_product($product_id);
            if (!$product) {
                $this->redirect_with_message('client-admin-portal-products', __('Product not found.', 'client-admin-portal'), true);
            }

            $name = sanitize_text_field($_POST['cap_product_name']);
            $regular_price = wc_format_decimal($_POST['cap_product_regular_price']);
            $sale_price = isset($_POST['cap_product_sale_price']) && $_POST['cap_product_sale_price'] !== '' ? wc_format_decimal($_POST['cap_product_sale_price']) : '';
            $short_description = wp_kses_post($_POST['cap_product_short_description']);
            $categories = isset($_POST['cap_product_categories']) ? array_map('absint', (array) $_POST['cap_product_categories']) : array();

            wp_update_post(array(
                'ID' => $product_id,
                'post_title' => $name,
            ));

            update_post_meta($product_id, '_regular_price', $regular_price);
            update_post_meta($product_id, '_price', $sale_price !== '' ? $sale_price : $regular_price);
            update_post_meta($product_id, '_sale_price', $sale_price);
            wp_set_object_terms($product_id, $categories, 'product_cat');
            wp_set_object_terms($product_id, 'simple', 'product_type');

            $product->set_short_description($short_description);
            $product->save();

            $this->redirect_with_message('client-admin-portal-products', __('Product updated successfully.', 'client-admin-portal'));
        }

        protected function trash_product() {
            if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'cap_trash_product')) {
                return;
            }

            $product_id = isset($_GET['product_id']) ? absint($_GET['product_id']) : 0;
            if (!$product_id) {
                $this->redirect_with_message('client-admin-portal-products', __('Invalid product.', 'client-admin-portal'), true);
            }

            $result = wp_trash_post($product_id);
            if ($result) {
                $this->redirect_with_message('client-admin-portal-products', __('Product moved to trash.', 'client-admin-portal'));
            } else {
                $this->redirect_with_message('client-admin-portal-products', __('Unable to move product to trash.', 'client-admin-portal'), true);
            }
        }

        protected function redirect_with_message($page, $message, $error = false) {
            $args = array('page' => $page);
            if ($error) {
                $args['cap_error'] = $message;
            } else {
                $args['cap_message'] = $message;
            }
            wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
            exit;
        }

        public function render_ads_page() {
            if (!current_user_can(self::CAPABILITY)) {
                return;
            }

            $campaigns = get_posts(array(
                'post_type' => self::CPT,
                'posts_per_page' => 20,
                'orderby' => 'date',
                'order' => 'DESC',
            ));

            $add_new_url = admin_url('post-new.php?post_type=' . self::CPT);
            ?>
            <div class="wrap cap-dashboard">
                <h1><?php esc_html_e('Ad Campaigns', 'client-admin-portal'); ?></h1>
                <p><a class="button button-primary" href="<?php echo esc_url($add_new_url); ?>"><?php esc_html_e('Create Campaign', 'client-admin-portal'); ?></a></p>
                <table class="widefat fixed">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Name', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Enabled', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Views', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Clicks', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Shortcode', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Actions', 'client-admin-portal'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($campaigns)) : ?>
                            <tr><td colspan="6"><?php esc_html_e('No campaigns found.', 'client-admin-portal'); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ($campaigns as $campaign) :
                                $enabled = get_post_meta($campaign->ID, '_cap_campaign_enabled', true) === '1';
                                $views = (int) get_post_meta($campaign->ID, '_cap_campaign_views', true);
                                $clicks = (int) get_post_meta($campaign->ID, '_cap_campaign_clicks', true);
                                ?>
                                <tr>
                                    <td><?php echo esc_html(get_the_title($campaign)); ?></td>
                                    <td><?php echo $enabled ? esc_html__('Yes', 'client-admin-portal') : esc_html__('No', 'client-admin-portal'); ?></td>
                                    <td><?php echo esc_html($views); ?></td>
                                    <td><?php echo esc_html($clicks); ?></td>
                                    <td>[client_ads id="<?php echo esc_html($campaign->post_name); ?>"]</td>
                                    <td>
                                        <a href="<?php echo esc_url(get_edit_post_link($campaign->ID)); ?>"><?php esc_html_e('Edit', 'client-admin-portal'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
        }
    }

    new Client_Admin_Portal();
}
