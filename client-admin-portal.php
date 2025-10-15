
<?php
/**
 * Plugin Name: Client Admin Portal
 * Plugin URI: https://soloeditor.com/
 * Description: Provides a simplified, role-based WooCommerce dashboard for clients with access to orders, customers, products, and ad campaigns.
 * Version: 1.0.0
 * Author: SoloEditor
 * Text Domain: client-admin-portal
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Client_Admin_Portal')) {
    final class Client_Admin_Portal
    {
        const VERSION = '1.0.0';
        const ROLE = 'client_manager';
        const CAPABILITY = 'manage_client_admin_portal';
        const CPT = 'ad_campaign';
        const MAX_IMAGES = 5;
        const MAX_IMAGE_SIZE = 512000; // 500 KB
        const CLICK_ACTION = 'cap_track_click';

        /**
         * Flag to ensure frontend assets are enqueued when a campaign is rendered.
         *
         * @var bool
         */
        protected $enqueue_frontend = false;

        public function __construct()
        {
            register_activation_hook(__FILE__, array($this, 'activate'));
            register_deactivation_hook(__FILE__, array($this, 'deactivate'));

            add_action('plugins_loaded', array($this, 'load_textdomain'));
            add_action('plugins_loaded', array($this, 'check_dependencies'));

            add_action('init', array($this, 'register_post_type'));
            add_action('add_meta_boxes', array($this, 'register_meta_boxes'));
            add_action('save_post_' . self::CPT, array($this, 'save_campaign_meta'));

            add_action('admin_menu', array($this, 'register_admin_menu'));
            add_action('admin_init', array($this, 'handle_product_actions'));
            add_action('admin_init', array($this, 'maybe_export_orders'));
            add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
            add_action('admin_head', array($this, 'restrict_admin_menu'));

            add_action('wp_enqueue_scripts', array($this, 'register_frontend_assets'));
            add_shortcode('client_ads', array($this, 'render_ads_shortcode'));
            add_action('wp_ajax_' . self::CLICK_ACTION, array($this, 'handle_click_tracking'));
            add_action('wp_ajax_nopriv_' . self::CLICK_ACTION, array($this, 'handle_click_tracking'));

            add_action('admin_post_cap_toggle_campaign', array($this, 'handle_toggle_campaign'));
            add_action('admin_post_cap_delete_campaign', array($this, 'handle_delete_campaign'));
        }

        public function activate()
        {
            if (!class_exists('WooCommerce')) {
                deactivate_plugins(plugin_basename(__FILE__));
                wp_die(esc_html__('Client Admin Portal requires WooCommerce to be active.', 'client-admin-portal'));
            }

            $capabilities = array(
                'read' => true,
                'edit_posts' => false,
                'delete_posts' => false,
                'upload_files' => true,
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
                'manage_product_terms' => true,
                self::CAPABILITY => true,
            );

            add_role(self::ROLE, __('Client Manager', 'client-admin-portal'), $capabilities);

            $admin = get_role('administrator');
            if ($admin && !$admin->has_cap(self::CAPABILITY)) {
                $admin->add_cap(self::CAPABILITY);
            }
        }

        public function deactivate()
        {
            $admin = get_role('administrator');
            if ($admin && $admin->has_cap(self::CAPABILITY)) {
                $admin->remove_cap(self::CAPABILITY);
            }
        }

        public function load_textdomain()
        {
            load_plugin_textdomain('client-admin-portal', false, dirname(plugin_basename(__FILE__)) . '/languages/');
        }

        public function check_dependencies()
        {
            if (class_exists('WooCommerce')) {
                return;
            }

            add_action('admin_notices', function () {
                echo '<div class="notice notice-error"><p>' . esc_html__('Client Admin Portal requires WooCommerce to be active.', 'client-admin-portal') . '</p></div>';
            });
        }

        public function register_post_type()
        {
            $labels = array(
                'name' => __('Ad Campaigns', 'client-admin-portal'),
                'singular_name' => __('Ad Campaign', 'client-admin-portal'),
                'add_new' => __('Add New', 'client-admin-portal'),
                'add_new_item' => __('Add New Campaign', 'client-admin-portal'),
                'edit_item' => __('Edit Campaign', 'client-admin-portal'),
                'new_item' => __('New Campaign', 'client-admin-portal'),
                'view_item' => __('View Campaign', 'client-admin-portal'),
                'search_items' => __('Search Campaigns', 'client-admin-portal'),
                'not_found' => __('No campaigns found.', 'client-admin-portal'),
                'not_found_in_trash' => __('No campaigns found in Trash.', 'client-admin-portal'),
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

        public function register_meta_boxes()
        {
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

        public function render_campaign_details_metabox($post)
        {
            wp_nonce_field('cap_save_campaign', 'cap_campaign_nonce');

            $link = get_post_meta($post->ID, '_ad_link', true);
            $enabled = get_post_meta($post->ID, '_ad_enabled', true);
            $start = get_post_meta($post->ID, '_ad_start_date', true);
            $end = get_post_meta($post->ID, '_ad_end_date', true);
            $views = (int) get_post_meta($post->ID, '_ad_views', true);
            $clicks = (int) get_post_meta($post->ID, '_ad_clicks', true);
            ?>
            <p>
                <label for="cap_campaign_link"><?php esc_html_e('Campaign Link (optional)', 'client-admin-portal'); ?></label>
                <input type="url" class="widefat" name="cap_campaign_link" id="cap_campaign_link" value="<?php echo esc_attr($link); ?>" />
            </p>
            <p>
                <label>
                    <input type="checkbox" name="cap_campaign_enabled" value="1" <?php checked($enabled, '1'); ?> />
                    <?php esc_html_e('Enable campaign', 'client-admin-portal'); ?>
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
                <strong><?php esc_html_e('Analytics', 'client-admin-portal'); ?>:</strong>
                <?php printf(esc_html__('Views: %1$d | Clicks: %2$d', 'client-admin-portal'), $views, $clicks); ?>
            </p>
            <?php
        }

        public function render_campaign_images_metabox($post)
        {
            $images = $this->get_campaign_images($post->ID);
            ?>
            <p><?php esc_html_e('Upload up to 5 images (JPG, PNG, GIF, WEBP) below 500 KB each.', 'client-admin-portal'); ?></p>
            <?php if (!empty($images)) : ?>
                <ul class="cap-campaign-images">
                    <?php foreach ($images as $image_id) : ?>
                        <li>
                            <?php echo wp_get_attachment_image($image_id, array(120, 120), false, array('class' => 'cap-campaign-image-thumb')); ?>
                            <label>
                                <input type="checkbox" name="cap_remove_images[]" value="<?php echo esc_attr($image_id); ?>" />
                                <?php esc_html_e('Remove', 'client-admin-portal'); ?>
                            </label>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p>
                <input type="file" name="cap_campaign_images[]" multiple accept="image/jpeg,image/png,image/gif,image/webp" />
            </p>
            <?php
        }

        protected function get_campaign_images($campaign_id)
        {
            $images = get_post_meta($campaign_id, '_ad_images', true);
            if (!is_array($images)) {
                $images = array();
            }

            return array_filter(array_map('absint', $images));
        }

        public function save_campaign_meta($post_id)
        {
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
            update_post_meta($post_id, '_ad_link', $link);

            $enabled = isset($_POST['cap_campaign_enabled']) ? '1' : '0';
            update_post_meta($post_id, '_ad_enabled', $enabled);

            $start = isset($_POST['cap_campaign_start']) ? sanitize_text_field($_POST['cap_campaign_start']) : '';
            $end = isset($_POST['cap_campaign_end']) ? sanitize_text_field($_POST['cap_campaign_end']) : '';
            update_post_meta($post_id, '_ad_start_date', $start);
            update_post_meta($post_id, '_ad_end_date', $end);

            $existing_images = $this->get_campaign_images($post_id);

            if (!empty($_POST['cap_remove_images'])) {
                $remove = array_map('absint', (array) $_POST['cap_remove_images']);
                $existing_images = array_values(array_diff($existing_images, $remove));
            }

            $new_images = $this->handle_campaign_uploads($post_id, count($existing_images));
            $images = array_slice(array_merge($existing_images, $new_images), 0, self::MAX_IMAGES);

            update_post_meta($post_id, '_ad_images', $images);
        }

        protected function handle_campaign_uploads($post_id, $existing_count)
        {
            if (empty($_FILES['cap_campaign_images']) || empty($_FILES['cap_campaign_images']['name'][0])) {
                return array();
            }

            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            $files = $_FILES['cap_campaign_images'];
            $allowed_mimes = array('image/jpeg', 'image/png', 'image/gif', 'image/webp');
            $uploaded = array();
            $remaining = self::MAX_IMAGES - (int) $existing_count;

            foreach ($files['name'] as $index => $name) {
                if ($remaining <= 0) {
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

                if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > self::MAX_IMAGE_SIZE) {
                    continue;
                }

                $type = wp_check_filetype_and_ext($file['tmp_name'], $file['name']);
                if (empty($type['type']) || !in_array($type['type'], $allowed_mimes, true)) {
                    continue;
                }

                $_FILES['cap_single_campaign_image'] = $file;
                $attachment_id = media_handle_upload('cap_single_campaign_image', $post_id);
                unset($_FILES['cap_single_campaign_image']);

                if (!is_wp_error($attachment_id)) {
                    $uploaded[] = (int) $attachment_id;
                    $remaining--;
                }
            }

            return $uploaded;
        }

        public function register_admin_menu()
        {
            add_menu_page(
                __('Client Dashboard', 'client-admin-portal'),
                __('Client Dashboard', 'client-admin-portal'),
                self::CAPABILITY,
                'client-admin-portal',
                array($this, 'render_dashboard_page'),
                'dashicons-admin-home',
                56
            );

            add_submenu_page(
                'client-admin-portal',
                __('Orders', 'client-admin-portal'),
                __('Orders', 'client-admin-portal'),
                self::CAPABILITY,
                'client-admin-portal-orders',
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

        public function restrict_admin_menu()
        {
            if (!current_user_can(self::CAPABILITY)) {
                return;
            }

            $user = wp_get_current_user();
            if (!$user || !in_array(self::ROLE, (array) $user->roles, true)) {
                return;
            }

            global $menu, $submenu;
            $allowed = array('client-admin-portal', 'profile.php');

            foreach ($menu as $index => $menu_item) {
                if (!in_array($menu_item[2], $allowed, true)) {
                    remove_menu_page($menu_item[2]);
                }
            }

            if (isset($submenu) && is_array($submenu)) {
                foreach ($submenu as $parent => $items) {
                    if ('client-admin-portal' !== $parent) {
                        unset($submenu[$parent]);
                    }
                }
            }
        }

        public function enqueue_admin_assets($hook)
        {
            if (strpos($hook, 'client-admin-portal') === false) {
                return;
            }

            wp_enqueue_style('client-admin-portal-admin', plugin_dir_url(__FILE__) . 'css/admin.css', array(), self::VERSION);
        }

        public function register_frontend_assets()
        {
            wp_register_style('client-admin-portal-frontend', plugin_dir_url(__FILE__) . 'css/frontend.css', array(), self::VERSION);
            wp_register_style('client-admin-portal-swiper', 'https://unpkg.com/swiper@10/swiper-bundle.min.css', array(), '10.0.0');
            wp_register_script('client-admin-portal-swiper', 'https://unpkg.com/swiper@10/swiper-bundle.min.js', array(), '10.0.0', true);
            wp_register_script('client-admin-portal-frontend', plugin_dir_url(__FILE__) . 'js/frontend.js', array('client-admin-portal-swiper'), self::VERSION, true);
        }

        protected function enqueue_frontend_assets()
        {
            if ($this->enqueue_frontend) {
                return;
            }

            wp_enqueue_style('client-admin-portal-swiper');
            wp_enqueue_style('client-admin-portal-frontend');
            wp_enqueue_script('client-admin-portal-swiper');
            wp_enqueue_script('client-admin-portal-frontend');

            wp_localize_script('client-admin-portal-frontend', 'ClientAdminPortal', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'action' => self::CLICK_ACTION,
            ));

            $this->enqueue_frontend = true;
        }

        public function render_dashboard_page()
        {
            ?>
            <div class="wrap cap-dashboard">
                <h1><?php esc_html_e('Client Dashboard', 'client-admin-portal'); ?></h1>
                <p><?php esc_html_e('Use the navigation to manage orders, customers, products, and ad campaigns.', 'client-admin-portal'); ?></p>
                <ul class="cap-dashboard-links">
                    <li><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=client-admin-portal-orders')); ?>"><?php esc_html_e('View Orders', 'client-admin-portal'); ?></a></li>
                    <li><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=client-admin-portal-customers')); ?>"><?php esc_html_e('View Customers', 'client-admin-portal'); ?></a></li>
                    <li><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=client-admin-portal-products')); ?>"><?php esc_html_e('Manage Products', 'client-admin-portal'); ?></a></li>
                    <li><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=client-admin-portal-ads')); ?>"><?php esc_html_e('Manage Campaigns', 'client-admin-portal'); ?></a></li>
                </ul>
            </div>
            <?php
        }

        public function render_orders_page()
        {
            if (!class_exists('WC_Order_Query')) {
                $this->render_dependency_notice();
                return;
            }

            $orders = wc_get_orders(array(
                'limit' => 25,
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
                            <th><?php esc_html_e('Date', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Status', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Total', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Customer', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Actions', 'client-admin-portal'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($orders)) : ?>
                            <tr><td colspan="6"><?php esc_html_e('No orders found.', 'client-admin-portal'); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ($orders as $order) : ?>
                                <tr>
                                    <td><?php echo esc_html($order->get_order_number()); ?></td>
                                    <td><?php echo esc_html($order->get_date_created() ? $order->get_date_created()->date_i18n(get_option('date_format') . ' ' . get_option('time_format')) : ''); ?></td>
                                    <td><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></td>
                                    <td><?php echo wp_kses_post($order->get_formatted_order_total()); ?></td>
                                    <td><?php echo esc_html($order->get_formatted_billing_full_name()); ?></td>
                                    <td>
                                        <a class="button" href="<?php echo esc_url(admin_url('post.php?post=' . $order->get_id() . '&action=edit')); ?>" target="_blank"><?php esc_html_e('View', 'client-admin-portal'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
        }

        public function maybe_export_orders()
        {
            if (!isset($_GET['cap_export_orders']) || !current_user_can(self::CAPABILITY)) {
                return;
            }

            if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'cap_export_orders')) {
                wp_die(esc_html__('You are not allowed to export orders.', 'client-admin-portal'));
            }

            if (!class_exists('WC_Order_Query')) {
                wp_die(esc_html__('WooCommerce is required to export orders.', 'client-admin-portal'));
            }

            $orders = wc_get_orders(array(
                'limit' => -1,
                'orderby' => 'date',
                'order' => 'DESC',
            ));

            nocache_headers();
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="client-orders.csv"');

            $output = fopen('php://output', 'w');
            fputcsv($output, array('Order ID', 'Date', 'Status', 'Customer', 'Total', 'Email'));

            foreach ($orders as $order) {
                fputcsv($output, array(
                    $order->get_order_number(),
                    $order->get_date_created() ? $order->get_date_created()->date_i18n('Y-m-d H:i:s') : '',
                    wc_get_order_status_name($order->get_status()),
                    $order->get_formatted_billing_full_name(),
                    html_entity_decode(strip_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8'),
                    $order->get_billing_email(),
                ));
            }

            fclose($output);
            exit;
        }

        public function render_customers_page()
        {
            if (!class_exists('WC_Customer')) {
                $this->render_dependency_notice();
                return;
            }

            $customers = get_users(array(
                'role' => 'customer',
                'orderby' => 'registered',
                'order' => 'DESC',
                'number' => 50,
            ));
            ?>
            <div class="wrap cap-dashboard">
                <h1><?php esc_html_e('Customers', 'client-admin-portal'); ?></h1>
                <table class="widefat fixed">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Name', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Email', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Registered', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Total Orders', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Total Spent', 'client-admin-portal'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($customers)) : ?>
                            <tr><td colspan="5"><?php esc_html_e('No customers found.', 'client-admin-portal'); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ($customers as $user) :
                                $customer = new WC_Customer($user->ID);
                                $name = trim($customer->get_first_name() . ' ' . $customer->get_last_name());
                                $name = $name ?: $user->display_name;
                                ?>
                                <tr>
                                    <td><?php echo esc_html($name); ?></td>
                                    <td><a href="mailto:<?php echo esc_attr($customer->get_email()); ?>"><?php echo esc_html($customer->get_email()); ?></a></td>
                                    <td><?php echo esc_html(mysql2date(get_option('date_format'), $user->user_registered)); ?></td>
                                    <td><?php echo esc_html($customer->get_order_count()); ?></td>
                                    <td><?php echo wp_kses_post(wc_price($customer->get_total_spent())); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
        }

        public function render_products_page()
        {
            if (!class_exists('WC_Product')) {
                $this->render_dependency_notice();
                return;
            }

            $edit_id = isset($_GET['product_id']) ? absint($_GET['product_id']) : 0;
            $editing_product = $edit_id ? wc_get_product($edit_id) : null;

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
                                <label for="cap_product_name"><?php esc_html_e('Product Name', 'client-admin-portal'); ?></label>
                                <input type="text" class="widefat" name="cap_product_name" id="cap_product_name" value="<?php echo esc_attr($editing_product ? $editing_product->get_name() : ''); ?>" required />
                            </p>
                            <p>
                                <label for="cap_product_regular_price"><?php esc_html_e('Regular Price', 'client-admin-portal'); ?></label>
                                <input type="number" step="0.01" min="0" class="widefat" name="cap_product_regular_price" id="cap_product_regular_price" value="<?php echo esc_attr($editing_product ? $editing_product->get_regular_price() : ''); ?>" required />
                            </p>
                            <p>
                                <label for="cap_product_sale_price"><?php esc_html_e('Sale Price', 'client-admin-portal'); ?></label>
                                <input type="number" step="0.01" min="0" class="widefat" name="cap_product_sale_price" id="cap_product_sale_price" value="<?php echo esc_attr($editing_product ? $editing_product->get_sale_price() : ''); ?>" />
                            </p>
                            <p>
                                <label for="cap_product_short_description"><?php esc_html_e('Short Description', 'client-admin-portal'); ?></label>
                                <textarea class="widefat" name="cap_product_short_description" id="cap_product_short_description" rows="4"><?php echo esc_textarea($editing_product ? $editing_product->get_short_description() : ''); ?></textarea>
                            </p>
                            <p>
                                <label for="cap_product_categories"><?php esc_html_e('Categories', 'client-admin-portal'); ?></label>
                                <select name="cap_product_categories[]" id="cap_product_categories" class="widefat" multiple>
                                    <?php foreach ($categories as $category) : ?>
                                        <option value="<?php echo esc_attr($category->term_id); ?>" <?php selected($editing_product && has_term($category->term_id, 'product_cat', $editing_product->get_id())); ?>><?php echo esc_html($category->name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </p>
                            <p>
                                <label for="cap_product_brand"><?php esc_html_e('Brand (comma separated)', 'client-admin-portal'); ?></label>
                                <input type="text" class="widefat" name="cap_product_brand" id="cap_product_brand" value="<?php echo esc_attr($editing_product ? $this->get_term_list($editing_product->get_id(), 'product_brand') : ''); ?>" />
                            </p>
                            <p>
                                <label for="cap_product_tags"><?php esc_html_e('Tags (comma separated)', 'client-admin-portal'); ?></label>
                                <input type="text" class="widefat" name="cap_product_tags" id="cap_product_tags" value="<?php echo esc_attr($editing_product ? $this->get_term_list($editing_product->get_id(), 'product_tag') : ''); ?>" />
                            </p>
                            <p>
                                <button type="submit" class="button button-primary"><?php echo $editing_product ? esc_html__('Update Product', 'client-admin-portal') : esc_html__('Add Product', 'client-admin-portal'); ?></button>
                                <?php if ($editing_product) : ?>
                                    <a class="button" href="<?php echo esc_url(remove_query_arg('product_id')); ?>"><?php esc_html_e('Cancel', 'client-admin-portal'); ?></a>
                                <?php endif; ?>
                            </p>
                        </form>
                    </div>
                    <div class="cap-product-column">
                        <h2><?php esc_html_e('Recent Products', 'client-admin-portal'); ?></h2>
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
                                                <a class="button" href="<?php echo esc_url(add_query_arg('product_id', $product->get_id())); ?>"><?php esc_html_e('Edit', 'client-admin-portal'); ?></a>
                                                <a class="button button-link-delete" href="<?php echo esc_url($this->get_trash_product_url($product->get_id())); ?>" onclick="return confirm('<?php echo esc_js(__('Move product to Trash?', 'client-admin-portal')); ?>');"><?php esc_html_e('Trash', 'client-admin-portal'); ?></a>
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

        protected function get_term_list($product_id, $taxonomy)
        {
            if (!$product_id || !taxonomy_exists($taxonomy)) {
                return '';
            }

            $terms = get_the_terms($product_id, $taxonomy);
            if (empty($terms) || is_wp_error($terms)) {
                return '';
            }

            return implode(', ', wp_list_pluck($terms, 'name'));
        }

        protected function get_trash_product_url($product_id)
        {
            return wp_nonce_url(add_query_arg(array('cap_action' => 'trash_product', 'product_id' => $product_id)), 'cap_trash_product');
        }

        public function handle_product_actions()
        {
            if (!current_user_can(self::CAPABILITY)) {
                return;
            }

            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cap_action'])) {
                $action = sanitize_key($_POST['cap_action']);

                if (!isset($_POST['cap_product_nonce']) || !wp_verify_nonce($_POST['cap_product_nonce'], 'cap_save_product')) {
                    $this->redirect_with_message('client-admin-portal-products', __('Invalid request.', 'client-admin-portal'), true);
                }

                switch ($action) {
                    case 'create_product':
                        $this->create_product();
                        break;
                    case 'update_product':
                        $this->update_product();
                        break;
                }
            }

            if (isset($_GET['cap_action']) && $_GET['cap_action'] === 'trash_product') {
                $this->trash_product();
            }
        }

        protected function create_product()
        {
            $name = sanitize_text_field($_POST['cap_product_name']);
            $regular_price = wc_format_decimal($_POST['cap_product_regular_price']);
            $sale_price = isset($_POST['cap_product_sale_price']) && $_POST['cap_product_sale_price'] !== '' ? wc_format_decimal($_POST['cap_product_sale_price']) : '';
            $short_description = wp_kses_post($_POST['cap_product_short_description']);
            $categories = isset($_POST['cap_product_categories']) ? array_map('absint', (array) $_POST['cap_product_categories']) : array();

            $product_id = wp_insert_post(array(
                'post_title' => $name,
                'post_status' => 'publish',
                'post_type' => 'product',
            ));

            if (is_wp_error($product_id) || !$product_id) {
                $this->redirect_with_message('client-admin-portal-products', __('Unable to create product.', 'client-admin-portal'), true);
            }

            $product = wc_get_product($product_id);
            $product->set_regular_price($regular_price);
            $product->set_price($sale_price !== '' ? $sale_price : $regular_price);
            $product->set_sale_price($sale_price);
            $product->set_short_description($short_description);
            $product->set_status('publish');
            $product->save();

            if (!empty($categories)) {
                wp_set_object_terms($product_id, $categories, 'product_cat');
            }

            $this->assign_text_taxonomy_terms($product_id, 'product_brand', isset($_POST['cap_product_brand']) ? wp_unslash($_POST['cap_product_brand']) : '');
            $this->assign_text_taxonomy_terms($product_id, 'product_tag', isset($_POST['cap_product_tags']) ? wp_unslash($_POST['cap_product_tags']) : '');

            $this->redirect_with_message('client-admin-portal-products', __('Product created successfully.', 'client-admin-portal'));
        }

        protected function update_product()
        {
            $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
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

            $product->set_regular_price($regular_price);
            $product->set_price($sale_price !== '' ? $sale_price : $regular_price);
            $product->set_sale_price($sale_price);
            $product->set_short_description($short_description);
            $product->save();

            wp_set_object_terms($product_id, $categories, 'product_cat');
            $this->assign_text_taxonomy_terms($product_id, 'product_brand', isset($_POST['cap_product_brand']) ? wp_unslash($_POST['cap_product_brand']) : '');
            $this->assign_text_taxonomy_terms($product_id, 'product_tag', isset($_POST['cap_product_tags']) ? wp_unslash($_POST['cap_product_tags']) : '');

            $this->redirect_with_message('client-admin-portal-products', __('Product updated successfully.', 'client-admin-portal'));
        }

        protected function trash_product()
        {
            if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'cap_trash_product')) {
                $this->redirect_with_message('client-admin-portal-products', __('Invalid request.', 'client-admin-portal'), true);
            }

            $product_id = isset($_GET['product_id']) ? absint($_GET['product_id']) : 0;
            if (!$product_id) {
                $this->redirect_with_message('client-admin-portal-products', __('Invalid product.', 'client-admin-portal'), true);
            }

            $result = wp_trash_post($product_id);
            if ($result) {
                $this->redirect_with_message('client-admin-portal-products', __('Product moved to trash.', 'client-admin-portal'));
            }

            $this->redirect_with_message('client-admin-portal-products', __('Unable to move product to trash.', 'client-admin-portal'), true);
        }

        protected function assign_text_taxonomy_terms($post_id, $taxonomy, $value)
        {
            if (!taxonomy_exists($taxonomy)) {
                return;
            }

            $terms = array_filter(array_map('trim', explode(',', (string) $value)));
            if (empty($terms)) {
                wp_set_object_terms($post_id, array(), $taxonomy);
                return;
            }

            wp_set_object_terms($post_id, $terms, $taxonomy);
        }

        protected function redirect_with_message($page, $message, $error = false)
        {
            $args = array('page' => $page);
            $args[$error ? 'cap_error' : 'cap_message'] = rawurlencode($message);
            wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
            exit;
        }

        protected function render_notices()
        {
            if (isset($_GET['cap_message'])) {
                echo '<div class="notice notice-success"><p>' . esc_html(rawurldecode($_GET['cap_message'])) . '</p></div>';
            }
            if (isset($_GET['cap_error'])) {
                echo '<div class="notice notice-error"><p>' . esc_html(rawurldecode($_GET['cap_error'])) . '</p></div>';
            }
        }

        protected function render_dependency_notice()
        {
            echo '<div class="wrap cap-dashboard"><h2>' . esc_html__('WooCommerce is required for this feature.', 'client-admin-portal') . '</h2></div>';
        }

        public function render_ads_page()
        {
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
                <p><a class="button button-primary" href="<?php echo esc_url($add_new_url); ?>"><?php esc_html_e('Add Campaign', 'client-admin-portal'); ?></a></p>
                <table class="widefat fixed">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Title', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Status', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Images', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Schedule', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Views', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Clicks', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Shortcode', 'client-admin-portal'); ?></th>
                            <th><?php esc_html_e('Actions', 'client-admin-portal'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($campaigns)) : ?>
                            <tr><td colspan="8"><?php esc_html_e('No campaigns found.', 'client-admin-portal'); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ($campaigns as $campaign) :
                                $images = $this->get_campaign_images($campaign->ID);
                                $enabled = get_post_meta($campaign->ID, '_ad_enabled', true) === '1';
                                $status = $this->is_campaign_displayable($campaign->ID) ? __('Active', 'client-admin-portal') : ($enabled ? __('Scheduled', 'client-admin-portal') : __('Disabled', 'client-admin-portal'));
                                $schedule = $this->get_campaign_schedule($campaign->ID);
                                $views = (int) get_post_meta($campaign->ID, '_ad_views', true);
                                $clicks = (int) get_post_meta($campaign->ID, '_ad_clicks', true);
                                $toggle_url = $this->get_toggle_campaign_url($campaign->ID, !$enabled);
                                $delete_url = $this->get_delete_campaign_url($campaign->ID);
                                ?>
                                <tr>
                                    <td><?php echo esc_html(get_the_title($campaign)); ?></td>
                                    <td><?php echo esc_html($status); ?></td>
                                    <td><?php echo esc_html(count($images)); ?></td>
                                    <td><?php echo esc_html($schedule); ?></td>
                                    <td><?php echo esc_html($views); ?></td>
                                    <td><?php echo esc_html($clicks); ?></td>
                                    <td>[client_ads id="<?php echo esc_html($campaign->post_name); ?>"]</td>
                                    <td class="cap-campaign-actions">
                                        <a class="button" href="<?php echo esc_url(get_edit_post_link($campaign->ID)); ?>"><?php esc_html_e('Edit', 'client-admin-portal'); ?></a>
                                        <a class="button" href="<?php echo esc_url($toggle_url); ?>"><?php echo $enabled ? esc_html__('Disable', 'client-admin-portal') : esc_html__('Enable', 'client-admin-portal'); ?></a>
                                        <a class="button button-link-delete" href="<?php echo esc_url($delete_url); ?>" onclick="return confirm('<?php echo esc_js(__('Delete this campaign permanently?', 'client-admin-portal')); ?>');"><?php esc_html_e('Delete', 'client-admin-portal'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
        }

        protected function get_campaign_schedule($campaign_id)
        {
            $start = get_post_meta($campaign_id, '_ad_start_date', true);
            $end = get_post_meta($campaign_id, '_ad_end_date', true);

            if (!$start && !$end) {
                return __('Always on', 'client-admin-portal');
            }

            $format = get_option('date_format');
            $parts = array();
            if ($start) {
                $parts[] = sprintf(__('From %s', 'client-admin-portal'), date_i18n($format, strtotime($start)));
            }
            if ($end) {
                $parts[] = sprintf(__('Until %s', 'client-admin-portal'), date_i18n($format, strtotime($end)));
            }

            return implode(' ', $parts);
        }

        protected function get_toggle_campaign_url($campaign_id, $enable)
        {
            return wp_nonce_url(add_query_arg(array(
                'action' => 'cap_toggle_campaign',
                'campaign_id' => $campaign_id,
                'state' => $enable ? 'enable' : 'disable',
            ), admin_url('admin-post.php')), 'cap_toggle_campaign');
        }

        public function handle_toggle_campaign()
        {
            if (!current_user_can(self::CAPABILITY)) {
                wp_die(esc_html__('You are not allowed to manage campaigns.', 'client-admin-portal'));
            }

            if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'cap_toggle_campaign')) {
                wp_die(esc_html__('Invalid request.', 'client-admin-portal'));
            }

            $campaign_id = isset($_GET['campaign_id']) ? absint($_GET['campaign_id']) : 0;
            $state = isset($_GET['state']) ? sanitize_key($_GET['state']) : '';

            if (!$campaign_id || !in_array($state, array('enable', 'disable'), true)) {
                wp_die(esc_html__('Invalid request.', 'client-admin-portal'));
            }

            update_post_meta($campaign_id, '_ad_enabled', $state === 'enable' ? '1' : '0');
            wp_safe_redirect(admin_url('admin.php?page=client-admin-portal-ads'));
            exit;
        }

        protected function get_delete_campaign_url($campaign_id)
        {
            return wp_nonce_url(add_query_arg(array(
                'action' => 'cap_delete_campaign',
                'campaign_id' => $campaign_id,
            ), admin_url('admin-post.php')), 'cap_delete_campaign');
        }

        public function handle_delete_campaign()
        {
            if (!current_user_can(self::CAPABILITY)) {
                wp_die(esc_html__('You are not allowed to manage campaigns.', 'client-admin-portal'));
            }

            if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'cap_delete_campaign')) {
                wp_die(esc_html__('Invalid request.', 'client-admin-portal'));
            }

            $campaign_id = isset($_GET['campaign_id']) ? absint($_GET['campaign_id']) : 0;
            if ($campaign_id) {
                wp_delete_post($campaign_id, true);
            }

            wp_safe_redirect(admin_url('admin.php?page=client-admin-portal-ads'));
            exit;
        }

        protected function is_campaign_displayable($campaign_id)
        {
            $enabled = get_post_meta($campaign_id, '_ad_enabled', true);
            if ($enabled !== '1') {
                return false;
            }

            $now = current_time('timestamp');
            $start = get_post_meta($campaign_id, '_ad_start_date', true);
            $end = get_post_meta($campaign_id, '_ad_end_date', true);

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

            $images = $this->get_campaign_images($campaign_id);
            if (empty($images)) {
                return false;
            }

            return true;
        }

        protected function increment_views($campaign_id)
        {
            $views = (int) get_post_meta($campaign_id, '_ad_views', true);
            update_post_meta($campaign_id, '_ad_views', $views + 1);
        }

        public function render_ads_shortcode($atts)
        {
            $atts = shortcode_atts(array('id' => ''), $atts, 'client_ads');
            $identifier = $atts['id'];
            if (!$identifier) {
                return '';
            }

            $campaign = is_numeric($identifier) ? get_post((int) $identifier) : get_page_by_path(sanitize_title($identifier), OBJECT, self::CPT);
            if (!$campaign || $campaign->post_type !== self::CPT) {
                return '';
            }

            if (!$this->is_campaign_displayable($campaign->ID)) {
                return '';
            }

            $images = $this->get_campaign_images($campaign->ID);
            $link = get_post_meta($campaign->ID, '_ad_link', true);

            $this->enqueue_frontend_assets();
            $this->increment_views($campaign->ID);

            $slides = '';
            foreach ($images as $image_id) {
                $url = wp_get_attachment_url($image_id);
                if (!$url) {
                    continue;
                }
                $alt = get_post_meta($image_id, '_wp_attachment_image_alt', true);
                $slides .= '<div class="swiper-slide"><img src="' . esc_url($url) . '" alt="' . esc_attr($alt) . '" /></div>';
            }

            if (empty($slides)) {
                return '';
            }

            $campaign_id = (int) $campaign->ID;
            $nonce = wp_create_nonce('cap-track-click');
            $has_multiple = count($images) > 1;

            $wrapper_classes = array('client-ad-campaign');
            if ($has_multiple) {
                $wrapper_classes[] = 'client-ad-campaign-carousel';
            }

            $content = '<div class="' . esc_attr(implode(' ', $wrapper_classes)) . '" data-campaign="' . esc_attr($campaign_id) . '" data-nonce="' . esc_attr($nonce) . '">';

            $inner = '';
            if ($has_multiple) {
                $inner .= '<div class="swiper cap-swiper-container"><div class="swiper-wrapper">' . $slides . '</div><div class="swiper-pagination"></div><div class="swiper-button-prev"></div><div class="swiper-button-next"></div></div>';
            } else {
                $inner .= '<div class="cap-single-image">' . $slides . '</div>';
            }

            if ($link) {
                $content .= '<a href="' . esc_url($link) . '" target="_blank" rel="noopener" class="cap-campaign-link">' . $inner . '</a>';
            } else {
                $content .= $inner;
            }

            $content .= '</div>';

            return $content;
        }

        public function handle_click_tracking()
        {
            check_ajax_referer('cap-track-click', 'nonce');

            $campaign_id = isset($_POST['campaign_id']) ? absint($_POST['campaign_id']) : 0;
            if (!$campaign_id) {
                wp_send_json_error();
            }

            $clicks = (int) get_post_meta($campaign_id, '_ad_clicks', true);
            update_post_meta($campaign_id, '_ad_clicks', $clicks + 1);

            wp_send_json_success();
        }
    }

    new Client_Admin_Portal();
}
