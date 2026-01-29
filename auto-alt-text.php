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

    public function __construct() {
        add_action('admin_menu', array($this, 'add_plugin_menu'));
        add_action('admin_post_process_post_images', array($this, 'process_post_images'));
        add_action('admin_post_reset_processed_posts', array($this, 'reset_processed_posts'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_filter('manage_edit-post_columns', array($this, 'add_images_column'));
        add_action('manage_post_posts_custom_column', array($this, 'render_images_column'), 10, 2);
        add_filter('manage_edit-post_sortable_columns', array($this, 'make_images_column_sortable'));
        add_action('pre_get_posts', array($this, 'sort_by_images_count'));
    }

    public function enqueue_admin_scripts($hook) {
        if ('toplevel_page_auto-alt-text' !== $hook) {
            return;
        }
        wp_enqueue_style('auto-alt-text-style', plugins_url('css/style.css', __FILE__));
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
            echo $count ? esc_html($count) : '0';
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

        if (isset($_GET['message'])) {
            if ($_GET['message'] === 'success') {
                echo '<div class="notice notice-success is-dismissible"><p>Xử lý thành công!</p></div>';
            } elseif ($_GET['message'] === 'reset_success') {
                echo '<div class="notice notice-success is-dismissible"><p>Đặt lại trạng thái thành công!</p></div>';
            }
        }

        $this->filter_status = $filter_status;
        $this->filter_publish = $filter_publish;

        include(plugin_dir_path(__FILE__) . 'templates/admin-page.php');
        wp_reset_postdata();
    }

    public function process_post_images() {
        if (!isset($_POST['process_post_images_nonce']) || 
            !wp_verify_nonce($_POST['process_post_images_nonce'], 'process_post_images_nonce')) {
            wp_die('Invalid request');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }

        $post_ids = isset($_POST['post_ids']) && is_array($_POST['post_ids']) ? array_map('intval', $_POST['post_ids']) : array();

        if (empty($post_ids)) {
            wp_redirect(add_query_arg('message', 'no-posts-selected', admin_url('admin.php?page=auto-alt-text')));
            exit;
        }

        foreach ($post_ids as $post_id) {
            $this->update_post_image_alts($post_id);
        }

        wp_redirect(add_query_arg('message', 'success', admin_url('admin.php?page=auto-alt-text')));
        exit;
    }

    public function reset_processed_posts() {
        if (!isset($_POST['reset_processed_nonce']) || 
            !wp_verify_nonce($_POST['reset_processed_nonce'], 'reset_processed_nonce')) {
            wp_die('Invalid request');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }

        $post_ids = isset($_POST['post_ids']) && is_array($_POST['post_ids']) ? array_map('intval', $_POST['post_ids']) : array();

        if (empty($post_ids)) {
            wp_redirect(add_query_arg('message', 'no-posts-selected', admin_url('admin.php?page=auto-alt-text')));
            exit;
        }

        foreach ($post_ids as $post_id) {
            delete_post_meta($post_id, self::META_KEY_PROCESSED);
            delete_post_meta($post_id, self::META_KEY_PROCESSED_DATE);
            delete_post_meta($post_id, self::META_KEY_IMAGES_COUNT);
        }

        wp_redirect(add_query_arg('message', 'reset_success', admin_url('admin.php?page=auto-alt-text')));
        exit;
    }

    private function update_post_image_alts($post_id) {
        $post = get_post($post_id);
        if (!$post) return;

        $content = $post->post_content;
        $post_title = $post->post_title;
        $processed_images_count = 0;
        $replacements = array();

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
                    $new_image_url = $this->rename_image_file($old_image_url, $new_filename, $post_id);
                    if ($new_image_url) {
                        $updated_img_tag = $this->update_alt_attribute($img_tag, $alt_text);
                        $updated_img_tag = str_replace($old_image_url, $new_image_url, $updated_img_tag);
                        $replacements[$img_position] = array(
                            'length' => strlen($img_tag),
                            'new_tag' => $updated_img_tag
                        );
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

        update_post_meta($post_id, self::META_KEY_PROCESSED, true);
        update_post_meta($post_id, self::META_KEY_PROCESSED_DATE, current_time('mysql'));
        update_post_meta($post_id, self::META_KEY_IMAGES_COUNT, $processed_images_count);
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

            return str_replace($upload_dir['basedir'], $upload_dir['baseurl'], $new_image_path);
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

function create_plugin_stylesheet() {
    $css_content = "
    .status-processed {
        color: #2fb344;
        font-weight: bold;
    }
    .status-pending {
        color: #666;
    }
    .post-status {
        padding: 3px 8px;
        border-radius: 3px;
        font-size: 12px;
    }
    .post-status-publish {
        background: #2fb344;
        color: white;
    }
    .post-status-draft {
        background: #666;
        color: white;
    }
    .post-status-pending {
        background: #f0ad4e;
        color: white;
    }
    .post-status-private {
        background: #5bc0de;
        color: white;
    }
    .row-actions {
        visibility: hidden;
        font-size: 12px;
        color: #666;
        padding: 2px 0;
    }
    .row-actions a {
        text-decoration: none;
    }
    tr:hover .row-actions {
        visibility: visible;
    }
    .row-actions .edit a {
        color: #0073aa;
    }
    .row-actions .view a {
        color: #006505;
    }
    .row-actions .reset a {
        color: #d63638;
    }
    ";
    
    $css_dir = plugin_dir_path(__FILE__) . 'css';
    if (!file_exists($css_dir)) {
        mkdir($css_dir, 0755, true);
    }
    
    file_put_contents($css_dir . '/style.css', $css_content);
}
register_activation_hook(__FILE__, 'create_plugin_stylesheet');