<?php
/*
Plugin Name: OTTH - Auto Image Attributes
Description: Tự động thêm thuộc tính alt, đổi tên tập tin ảnh, xử lý kích thước phụ, hỗ trợ tiếng Việt, sắp xếp theo số lượng ảnh và đặt lại trạng thái xử lý
Version: 1.6
Author: quynv.cs
*/

if (!defined('ABSPATH')) {
    exit;
}

class AutoAltTextBasic {
    const META_KEY_PROCESSED = '_auto_alt_processed';
    const META_KEY_PROCESSED_DATE = '_auto_alt_processed_date';
    const META_KEY_IMAGES_COUNT = '_processed_images_count';
    const OPTION_IMAGE_REDIRECTS = 'otth_alt_text_image_redirects';
    const LOCK_PREFIX = 'otth_alt_lock_';
    const AJAX_NONCE_ACTION = 'otth_alt_text_ajax';
    const META_KEY_AUTO_PROCESS = '_otth_auto_process_on_publish';
    const AUTO_PROCESS_NONCE_ACTION = 'otth_auto_process_meta_box';

    public function __construct() {
        add_action('admin_menu', array($this, 'add_plugin_menu'));
        add_action('wp_ajax_otth_process_post', array($this, 'ajax_process_post'));
        add_action('wp_ajax_otth_reset_post', array($this, 'ajax_reset_post'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_filter('manage_edit-post_columns', array($this, 'add_images_column'));
        add_action('manage_post_posts_custom_column', array($this, 'render_images_column'), 10, 2);
        add_filter('manage_edit-post_sortable_columns', array($this, 'make_images_column_sortable'));
        add_action('pre_get_posts', array($this, 'sort_by_images_count'));
        add_action('template_redirect', array($this, 'maybe_redirect_renamed_image'));
        add_action('add_meta_boxes', array($this, 'add_process_meta_box'));
        add_action('save_post_post', array($this, 'save_process_meta_box'));
        add_action('transition_post_status', array($this, 'maybe_auto_process_on_publish'), 10, 3);
        add_action('admin_notices', array($this, 'show_auto_process_notice'));
    }

    public function add_process_meta_box() {
        add_meta_box(
            'otth_auto_process',
            'Auto Image Attributes',
            array($this, 'render_process_meta_box'),
            'post',
            'side',
            'default'
        );
    }

    public function render_process_meta_box($post) {
        wp_nonce_field(self::AUTO_PROCESS_NONCE_ACTION, 'otth_auto_process_nonce');
        $checked = get_post_meta($post->ID, self::META_KEY_AUTO_PROCESS, true);
        $already_processed = get_post_meta($post->ID, self::META_KEY_PROCESSED, true);
        ?>
        <label style="display:flex; align-items:flex-start; gap:6px;">
            <input type="checkbox" name="otth_auto_process_on_publish" value="1" <?php checked($checked, '1'); ?>>
            <span>Tự động xử lý ảnh (gắn alt + đổi tên chuẩn SEO) ngay sau khi Xuất bản</span>
        </label>
        <?php if ($already_processed) : ?>
            <p class="description" style="margin-top:6px;">Bài viết này đã được xử lý trước đó, sẽ không xử lý lại.</p>
        <?php else : ?>
            <p class="description" style="margin-top:6px;">Nếu không chọn, bạn có thể xử lý sau tại trang <strong>Auto Image Attributes</strong>.</p>
        <?php endif;
    }

    public function save_process_meta_box($post_id) {
        if (!isset($_POST['otth_auto_process_nonce']) ||
            !wp_verify_nonce($_POST['otth_auto_process_nonce'], self::AUTO_PROCESS_NONCE_ACTION)) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (!empty($_POST['otth_auto_process_on_publish'])) {
            update_post_meta($post_id, self::META_KEY_AUTO_PROCESS, '1');
        } else {
            delete_post_meta($post_id, self::META_KEY_AUTO_PROCESS);
        }
    }

    public function maybe_auto_process_on_publish($new_status, $old_status, $post) {
        if ($post->post_type !== 'post' || $new_status !== 'publish' || $old_status === 'publish') {
            return;
        }

        if (wp_is_post_autosave($post) || wp_is_post_revision($post)) {
            return;
        }

        // Ưu tiên đọc trực tiếp từ $_POST vì hook này chạy trước save_post (meta box
        // chưa kịp lưu); nếu request không có nonce (VD: WP-Cron publish bài hẹn giờ),
        // dùng lại giá trị đã lưu từ lần sửa gần nhất.
        if (isset($_POST['otth_auto_process_nonce']) &&
            wp_verify_nonce($_POST['otth_auto_process_nonce'], self::AUTO_PROCESS_NONCE_ACTION)) {
            $should_auto_process = !empty($_POST['otth_auto_process_on_publish']);
        } else {
            $should_auto_process = (bool) get_post_meta($post->ID, self::META_KEY_AUTO_PROCESS, true);
        }

        if (!$should_auto_process || get_post_meta($post->ID, self::META_KEY_PROCESSED, true)) {
            return;
        }

        $count = $this->update_post_image_alts($post->ID);
        set_transient('otth_auto_process_notice_' . $post->ID, $count, 60);
    }

    public function show_auto_process_notice() {
        global $pagenow;
        if ($pagenow !== 'post.php' || empty($_GET['post'])) {
            return;
        }

        $post_id = intval($_GET['post']);
        $count = get_transient('otth_auto_process_notice_' . $post_id);
        if ($count === false) {
            return;
        }

        delete_transient('otth_auto_process_notice_' . $post_id);
        printf(
            '<div class="notice notice-success is-dismissible"><p>Auto Image Attributes: đã tự động gắn alt và đổi tên %d ảnh sau khi xuất bản.</p></div>',
            intval($count)
        );
    }

    public function enqueue_admin_scripts($hook) {
        if ('toplevel_page_auto-alt-text' !== $hook) {
            return;
        }

        // filemtime làm version: mỗi lần sửa CSS/JS trình duyệt tự nhận bản mới,
        // không cần nhớ bump số version thủ công (tránh dính cache cũ).
        $style_file = plugin_dir_path(__FILE__) . 'css/style.css';
        $script_file = plugin_dir_path(__FILE__) . 'js/admin.js';

        wp_enqueue_style('auto-alt-text-style', plugins_url('css/style.css', __FILE__), array(), file_exists($style_file) ? filemtime($style_file) : false);
        wp_enqueue_style('dashicons');
        wp_enqueue_script('auto-alt-text-admin', plugins_url('js/admin.js', __FILE__), array(), file_exists($script_file) ? filemtime($script_file) : false, true);
        wp_localize_script('auto-alt-text-admin', 'otthAltText', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::AJAX_NONCE_ACTION),
        ));
    }

    // Ảnh đã đổi tên trong quá khứ 404 trên URL cũ; WP vẫn route request vào đây
    // (rewrite rule mặc định !-f), nên bắt và 301 sang URL mới để giữ index/backlink.
    public function maybe_redirect_renamed_image() {
        if (!is_404()) {
            return;
        }

        $request_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!$request_path) {
            return;
        }

        $upload_dir = wp_upload_dir();
        $base_path = parse_url($upload_dir['baseurl'], PHP_URL_PATH);
        if (strpos($request_path, $base_path) !== 0) {
            return;
        }

        $relative = ltrim(substr($request_path, strlen($base_path)), '/');
        $map = get_option(self::OPTION_IMAGE_REDIRECTS, array());
        if (!isset($map[$relative])) {
            return;
        }

        $target = $map[$relative];
        $seen = array($relative => true);
        while (isset($map[$target]) && empty($seen[$target])) {
            $seen[$target] = true;
            $target = $map[$target];
        }

        wp_safe_redirect($upload_dir['baseurl'] . '/' . $target, 301);
        exit;
    }

    private function acquire_lock($post_id) {
        $key = self::LOCK_PREFIX . $post_id;
        if (get_transient($key)) {
            return false;
        }
        set_transient($key, 1, 60);
        return true;
    }

    private function release_lock($post_id) {
        delete_transient(self::LOCK_PREFIX . $post_id);
    }

    public function add_plugin_menu() {
        add_menu_page(
            'Auto Image Attributes',
            'Auto Image Attributes',
            'manage_options',
            'auto-alt-text',
            array($this, 'render_admin_page'),
            'dashicons-images-alt2'
        );
    }

    public function add_images_column($columns) {
        $columns['images_count'] = 'Hình ảnh';
        return $columns;
    }

    public function render_images_column($column, $post_id) {
        if ($column === 'images_count') {
            $count = get_post_meta($post_id, self::META_KEY_IMAGES_COUNT, true);
            if ($count === '') {
                $post = get_post($post_id);
                preg_match_all('/<img[^>]+>/i', $post->post_content, $matches);
                $count = count($matches[0]);
            }
            echo esc_html($count ?: '0');
        }
    }

    public function make_images_column_sortable($columns) {
        $columns['images_count'] = 'images_count';
        return $columns;
    }

    public function sort_by_images_count($query) {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }

        if ($query->get('orderby') === 'images_count') {
            $query->set('meta_key', self::META_KEY_IMAGES_COUNT);
            $query->set('orderby', 'meta_value_num');
        }
    }

    public function render_admin_page() {
        $posts_per_page = 20;
        $current_page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
        $filter_status = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : 'all';
        $filter_publish = isset($_GET['publish']) ? sanitize_text_field($_GET['publish']) : 'all';
        $offset = ($current_page - 1) * $posts_per_page;

        $args = array(
            'post_type' => 'post',
            'posts_per_page' => $posts_per_page,
            'offset' => $offset,
            'orderby' => 'date',
            'order' => 'DESC'
        );

        if ($filter_publish !== 'all') {
            $args['post_status'] = $filter_publish;
        } else {
            $args['post_status'] = array('publish', 'draft', 'pending');
        }

        if ($filter_status !== 'all') {
            $args['meta_query'] = array(
                array(
                    'key' => self::META_KEY_PROCESSED,
                    'value' => ($filter_status === 'processed') ? '1' : '',
                    'compare' => ($filter_status === 'processed') ? '=' : 'NOT EXISTS'
                )
            );
        }

        $query = new WP_Query($args);
        $total_posts = $query->found_posts;
        $total_pages = ceil($total_posts / $posts_per_page);

        $stats_all = new WP_Query(array(
            'post_type' => 'post',
            'post_status' => array('publish', 'draft', 'pending'),
            'posts_per_page' => 1,
            'fields' => 'ids',
        ));
        $stats_total = $stats_all->found_posts;

        $stats_processed_query = new WP_Query(array(
            'post_type' => 'post',
            'post_status' => array('publish', 'draft', 'pending'),
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => array(
                array('key' => self::META_KEY_PROCESSED, 'value' => '1', 'compare' => '=')
            ),
        ));
        $stats_processed = $stats_processed_query->found_posts;
        $stats_pending = $stats_total - $stats_processed;

        $this->filter_status = $filter_status;
        $this->filter_publish = $filter_publish;

        include(plugin_dir_path(__FILE__) . 'templates/admin-page.php');
        wp_reset_postdata();
    }

    public function ajax_process_post() {
        check_ajax_referer(self::AJAX_NONCE_ACTION, 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized access'), 403);
        }

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if (!$post_id || !get_post($post_id)) {
            wp_send_json_error(array('message' => 'Bài viết không hợp lệ'));
        }

        if (get_post_meta($post_id, self::META_KEY_PROCESSED, true)) {
            wp_send_json_success(array('skipped' => true, 'message' => 'Đã xử lý trước đó'));
        }

        if (!$this->acquire_lock($post_id)) {
            wp_send_json_error(array('message' => 'Bài viết đang được xử lý, vui lòng thử lại'));
        }

        $processed_images_count = $this->update_post_image_alts($post_id);
        $this->release_lock($post_id);

        wp_send_json_success(array(
            'skipped' => false,
            'images_count' => $processed_images_count,
        ));
    }

    public function ajax_reset_post() {
        check_ajax_referer(self::AJAX_NONCE_ACTION, 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized access'), 403);
        }

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if (!$post_id || !get_post($post_id)) {
            wp_send_json_error(array('message' => 'Bài viết không hợp lệ'));
        }

        delete_post_meta($post_id, self::META_KEY_PROCESSED);
        delete_post_meta($post_id, self::META_KEY_PROCESSED_DATE);
        delete_post_meta($post_id, self::META_KEY_IMAGES_COUNT);

        wp_send_json_success();
    }

    private function update_post_image_alts($post_id) {
        $post = get_post($post_id);
        if (!$post) return 0;

        $content = $post->post_content;
        $post_title = $post->post_title;
        $processed_images_count = 0;
        $replacements = array();
        $image_redirects = array();

        $pattern = '/<img[^>]+>/i';
        preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE);

        if (!empty($matches[0])) {
            foreach ($matches[0] as $index => $match) {
                $img_tag = $match[0];
                $img_position = $match[1];

                $closest_heading = $this->find_closest_heading_by_regex($content, $img_position);
                $alt_text = $this->process_heading_for_alt($post_title, $closest_heading);
                // Thêm hậu tố để tránh trùng tên
                $new_filename = $this->generate_image_filename($alt_text . '-' . $index);

                preg_match('/src=["\'](.*?)["\']/i', $img_tag, $src_match);
                $old_image_url = $src_match[1] ?? '';

                if ($old_image_url) {
                    $rename_result = $this->rename_image_file($old_image_url, $new_filename, $post_id);
                    if ($rename_result) {
                        $updated_img_tag = $this->update_alt_attribute($img_tag, $alt_text);
                        $updated_img_tag = str_replace($old_image_url, $rename_result['url'], $updated_img_tag);
                        $replacements[$img_position] = array(
                            'length' => strlen($img_tag),
                            'new_tag' => $updated_img_tag
                        );
                        $image_redirects[$rename_result['old_relative']] = $rename_result['new_relative'];
                        $processed_images_count++;
                    }
                }
            }

            // Thay thế nội dung một lần sau khi thu thập tất cả các thay đổi
            krsort($replacements); // Sắp xếp giảm dần để tránh lệch vị trí
            foreach ($replacements as $position => $data) {
                $content = substr_replace($content, $data['new_tag'], $position, $data['length']);
            }
        }

        wp_update_post(array(
            'ID' => $post_id,
            'post_content' => $content
        ));

        if (!empty($image_redirects)) {
            $map = get_option(self::OPTION_IMAGE_REDIRECTS, array());
            $map = array_merge($map, $image_redirects);
            update_option(self::OPTION_IMAGE_REDIRECTS, $map, false);
        }

        update_post_meta($post_id, self::META_KEY_PROCESSED, true);
        update_post_meta($post_id, self::META_KEY_PROCESSED_DATE, current_time('mysql'));
        update_post_meta($post_id, self::META_KEY_IMAGES_COUNT, $processed_images_count);

        return $processed_images_count;
    }

    private function remove_vietnamese_accents($str) {
        $accents = array(
            'à'=>'a', 'á'=>'a', 'ả'=>'a', 'ã'=>'a', 'ạ'=>'a',
            'ă'=>'a', 'ằ'=>'a', 'ắ'=>'a', 'ẳ'=>'a', 'ẵ'=>'a', 'ặ'=>'a',
            'â'=>'a', 'ầ'=>'a', 'ấ'=>'a', 'ẩ'=>'a', 'ẫ'=>'a', 'ậ'=>'a',
            'è'=>'e', 'é'=>'e', 'ẻ'=>'e', 'ẽ'=>'e', 'ẹ'=>'e',
            'ê'=>'e', 'ề'=>'e', 'ế'=>'e', 'ể'=>'e', 'ễ'=>'e', 'ệ'=>'e',
            'ì'=>'i', 'í'=>'i', 'ỉ'=>'i', 'ĩ'=>'i', 'ị'=>'i',
            'ò'=>'o', 'ó'=>'o', 'ỏ'=>'o', 'õ'=>'o', 'ọ'=>'o',
            'ô'=>'o', 'ồ'=>'o', 'ố'=>'o', 'ổ'=>'o', 'ỗ'=>'o', 'ộ'=>'o',
            'ơ'=>'o', 'ờ'=>'o', 'ớ'=>'o', 'ở'=>'o', 'ỡ'=>'o', 'ợ'=>'o',
            'ù'=>'u', 'ú'=>'u', 'ủ'=>'u', 'ũ'=>'u', 'ụ'=>'u',
            'ư'=>'u', 'ừ'=>'u', 'ứ'=>'u', 'ử'=>'u', 'ữ'=>'u', 'ự'=>'u',
            'ỳ'=>'y', 'ý'=>'y', 'ỷ'=>'y', 'ỹ'=>'y', 'ỵ'=>'y',
            'đ'=>'d',
            'À'=>'A', 'Á'=>'A', 'Ả'=>'A', 'Ã'=>'A', 'Ạ'=>'A',
            'Ă'=>'A', 'Ằ'=>'A', 'Ắ'=>'A', 'Ẳ'=>'A', 'Ẵ'=>'A', 'Ặ'=>'A',
            'Â'=>'A', 'Ầ'=>'A', 'Ấ'=>'A', 'Ẩ'=>'A', 'Ẫ'=>'A', 'Ậ'=>'A',
            'È'=>'E', 'É'=>'E', 'Ẻ'=>'E', 'Ẽ'=>'E', 'Ẹ'=>'E',
            'Ê'=>'E', 'Ề'=>'E', 'Ế'=>'E', 'Ể'=>'E', 'Ễ'=>'E', 'Ệ'=>'E',
            'Ì'=>'I', 'Í'=>'I', 'Ỉ'=>'I', 'Ĩ'=>'I', 'Ị'=>'I',
            'Ò'=>'O', 'Ó'=>'O', 'Ỏ'=>'O', 'Õ'=>'O', 'Ọ'=>'O',
            'Ô'=>'O', 'Ồ'=>'O', 'Ố'=>'O', 'Ổ'=>'O', 'Ỗ'=>'O', 'Ộ'=>'O',
            'Ơ'=>'O', 'Ờ'=>'O', 'Ớ'=>'O', 'Ở'=>'O', 'Ỡ'=>'O', 'Ợ'=>'O',
            'Ù'=>'U', 'Ú'=>'U', 'Ủ'=>'U', 'Ũ'=>'U', 'Ụ'=>'U',
            'Ư'=>'U', 'Ừ'=>'U', 'Ứ'=>'U', 'Ử'=>'U', 'Ữ'=>'U', 'Ự'=>'U',
            'Ỳ'=>'Y', 'Ý'=>'Y', 'Ỷ'=>'Y', 'Ỹ'=>'Y', 'Ỵ'=>'Y',
            'Đ'=>'D'
        );
        return strtr($str, $accents);
    }

    private function generate_image_filename($alt_text) {
        $filename = $this->remove_vietnamese_accents($alt_text);
        $filename = strtolower($filename);
        $filename = preg_replace('/[^a-z0-9\s-]/', '', $filename);
        $filename = preg_replace('/\s+/', '-', $filename);
        $filename = trim($filename, '-');
        
        if (strlen($filename) > 50) {
            $filename = substr($filename, 0, 50);
            $filename = rtrim($filename, '-');
        }
        
        return $filename;
    }

    private function rename_image_file($old_image_url, $new_filename_base, $post_id) {
        $upload_dir = wp_upload_dir();
        $old_image_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $old_image_url);
        
        if (!file_exists($old_image_path)) {
            return false;
        }

        $attachment_id = $this->get_attachment_id_from_url($old_image_url);
        if ($attachment_id) {
            $this->delete_old_image_sizes($attachment_id, $old_image_path);
        }

        $path_info = pathinfo($old_image_path);
        $extension = $path_info['extension'];
        $new_filename = $new_filename_base . '.' . $extension;
        $new_image_path = $path_info['dirname'] . '/' . $new_filename;
        $counter = 1;

        while (file_exists($new_image_path)) {
            $new_filename = $new_filename_base . '-' . $counter . '.' . $extension;
            $new_image_path = $path_info['dirname'] . '/' . $new_filename;
            $counter++;
        }

        if (rename($old_image_path, $new_image_path)) {
            if (class_exists('Imagick')) {
                try {
                    $image = new Imagick($new_image_path);
                    $image->setImageCompressionQuality(85);
                    $image->writeImage($new_image_path);
                    $image->destroy();
                } catch (Exception $e) {
                    // Bỏ qua nếu nén thất bại
                }
            }

            if ($attachment_id) {
                $relative_path = str_replace($upload_dir['basedir'] . '/', '', $new_image_path);
                update_post_meta($attachment_id, '_wp_attached_file', $relative_path);
                $metadata = wp_generate_attachment_metadata($attachment_id, $new_image_path);
                wp_update_attachment_metadata($attachment_id, $metadata);
            }

            return array(
                'url' => str_replace($upload_dir['basedir'], $upload_dir['baseurl'], $new_image_path),
                'old_relative' => ltrim(str_replace($upload_dir['basedir'], '', $old_image_path), '/'),
                'new_relative' => ltrim(str_replace($upload_dir['basedir'], '', $new_image_path), '/'),
            );
        }

        return false;
    }

    private function delete_old_image_sizes($attachment_id, $old_image_path) {
        $metadata = wp_get_attachment_metadata($attachment_id);
        if (!$metadata || empty($metadata['sizes'])) {
            return;
        }

        $upload_dir = wp_upload_dir();
        $base_dir = pathinfo($old_image_path, PATHINFO_DIRNAME);

        foreach ($metadata['sizes'] as $size) {
            $file = $base_dir . '/' . $size['file'];
            if (file_exists($file)) {
                @unlink($file);
            }
        }
    }

    private function get_attachment_id_from_url($url) {
        global $wpdb;
        $attachment = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM $wpdb->posts WHERE guid = %s AND post_type = 'attachment'",
            $url
        ));
        return $attachment ? $attachment[0] : false;
    }

    private function find_closest_heading_by_regex($content, $img_position) {
        $content_before = substr($content, 0, $img_position);
        
        preg_match_all('/<h3[^>]*>(.*?)<\/h3>/is', $content_before, $h3_matches, PREG_SET_ORDER);
        if (!empty($h3_matches)) {
            $last_h3 = end($h3_matches);
            return strip_tags($last_h3[1]);
        }
        
        preg_match_all('/<h2[^>]*>(.*?)<\/h2>/is', $content_before, $h2_matches, PREG_SET_ORDER);
        if (!empty($h2_matches)) {
            $last_h2 = end($h2_matches);
            return strip_tags($last_h2[1]);
        }
        
        return null;
    }

    private function update_alt_attribute($img_tag, $alt_text) {
        $alt_text = html_entity_decode($alt_text, ENT_QUOTES, 'UTF-8');
        $alt_text = esc_attr($alt_text);
        
        if (preg_match('/alt=(["\'])(.*?)\1/', $img_tag)) {
            return preg_replace('/alt=(["\'])(.*?)\1/', 'alt="' . $alt_text . '"', $img_tag);
        }
        
        return str_replace('>', ' alt="' . $alt_text . '">', $img_tag);
    }

    private function clean_text($text) {
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = trim($text);
        $text = preg_replace('/[–\-_\[\]\(\)\{\}\"\'\?\!\/\\\&\$\#\@\,\;\:\<\>]/', ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    private function process_heading_for_alt($h1_text, $heading_text = null) {
        $alt_text = '';
        
        $h1_text = $this->clean_text($h1_text);
        if (strpos($h1_text, '.') !== false) {
            $h1_parts = explode('.', $h1_text);
            $alt_text = trim($h1_parts[0]);
        } else {
            $alt_text = $h1_text;
        }
    
        if ($heading_text) {
            $heading_text = $this->clean_text($heading_text);
            if (strpos($heading_text, '.') !== false) {
                $heading_parts = explode('.', $heading_text);
                $heading_text = trim(end($heading_parts));
                $heading_text = preg_replace('/^\d+\s*/', '', $heading_text);
            }
            
            if (!empty($heading_text)) {
                $alt_text .= ' ' . $heading_text;
            }
        }
    
        $alt_text = trim($alt_text);
        if (mb_strlen($alt_text) > 125) {
            $words = explode(' ', $alt_text);
            $new_alt = '';
            foreach ($words as $word) {
                if (mb_strlen($new_alt . ' ' . $word) > 125) {
                    break;
                }
                $new_alt .= ($new_alt ? ' ' : '') . $word;
            }
            $alt_text = $new_alt;
        }
    
        return $alt_text;
    }
}

new AutoAltTextBasic();