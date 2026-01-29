<?php
if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="wrap">
    <h1>Auto Alt Text Basic</h1>

    <!-- Bộ lọc -->
    <div style="margin-bottom: 20px;">
        <form method="get">
            <input type="hidden" name="page" value="auto-alt-text">
            <input type="hidden" name="paged" value="<?php echo esc_attr($current_page); ?>">

            <label for="status_filter">Trạng thái xử lý: </label>
            <select name="status" id="status_filter" onchange="this.form.submit()">
                <option value="all" <?php selected($filter_status, 'all'); ?>>Tất cả</option>
                <option value="processed" <?php selected($filter_status, 'processed'); ?>>Đã xử lý</option>
                <option value="pending" <?php selected($filter_status, 'pending'); ?>>Chưa xử lý</option>
            </select>

            <label for="publish_filter" style="margin-left: 20px;">Trạng thái bài viết: </label>
            <select name="publish" id="publish_filter" onchange="this.form.submit()">
                <option value="all" <?php selected($filter_publish, 'all'); ?>>Tất cả</option>
                <option value="publish" <?php selected($filter_publish, 'publish'); ?>>Đã xuất bản</option>
                <option value="draft" <?php selected($filter_publish, 'draft'); ?>>Bản nháp</option>
                <option value="pending" <?php selected($filter_publish, 'pending'); ?>>Đang chờ duyệt</option>
            </select>
        </form>
    </div>

    <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
        <?php wp_nonce_field('process_post_images_nonce', 'process_post_images_nonce'); ?>
        <input type="hidden" name="action" value="process_post_images">
        
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th scope="col" class="manage-column column-cb check-column">
                        <input type="checkbox" id="cb-select-all">
                    </th>
                    <th scope="col">Tiêu đề</th>
                    <th scope="col">Trạng thái xử lý</th>
                    <th scope="col">Trạng thái bài viết</th>
                    <th scope="col">Hình ảnh</th>
                    <th scope="col">Hành động</th>
                </tr>
            </thead>
            <tbody>
                <?php while ($query->have_posts()) : $query->the_post(); ?>
                    <tr>
                        <th scope="row" class="check-column">
                            <input type="checkbox" name="post_ids[]" value="<?php echo get_the_ID(); ?>">
                        </th>
                        <td><?php the_title(); ?></td>
                        <td>
                            <?php
                            $processed = get_post_meta(get_the_ID(), AutoAltTextBasic::META_KEY_PROCESSED, true);
                            echo $processed ? '<span class="status-processed">Đã xử lý</span>' : '<span class="status-pending">Chưa xử lý</span>';
                            ?>
                        </td>
                        <td>
                            <span class="post-status post-status-<?php echo get_post_status(); ?>">
                                <?php echo get_post_status(); ?>
                            </span>
                        </td>
                        <td><?php echo get_post_meta(get_the_ID(), AutoAltTextBasic::META_KEY_IMAGES_COUNT, true) ?: '0'; ?></td>
                        <td>
                            <span class="row-actions">
                                <span class="edit"><a href="<?php echo get_edit_post_link(); ?>">Sửa</a> | </span>
                                <span class="view"><a href="<?php echo get_permalink(); ?>">Xem</a><?php if ($processed) { ?> | </span>
                                <span class="reset"><a href="#" class="reset-post" data-post-id="<?php echo get_the_ID(); ?>">Reset Processed</a><?php } ?></span>
                            </span>
                        </td>
                    </tr>
                <?php endwhile; ?>
            </tbody>
        </table>

        <div class="tablenav bottom">
            <div class="tablenav-pages">
                <?php
                $big = 999999999;
                echo paginate_links(array(
                    'base' => str_replace($big, '%#%', esc_url(get_pagenum_link($big))),
                    'format' => '?paged=%#%',
                    'current' => $current_page,
                    'total' => $total_pages,
                ));
                ?>
            </div>
        </div>

        <p class="submit">
            <input type="submit" class="button button-primary" value="Xử lý bài viết đã chọn">
            <input type="button" class="button" id="reset-processed-btn" value="Đặt lại trạng thái đã xử lý">
        </p>
    </form>

    <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" id="reset-processed-form" style="display:none;">
        <?php wp_nonce_field('reset_processed_nonce', 'reset_processed_nonce'); ?>
        <input type="hidden" name="action" value="reset_processed_posts">
        <!-- Sẽ thêm động các input hidden cho post_ids[] -->
    </form>

    <script>
        document.getElementById('cb-select-all').onclick = function() {
            var checkboxes = document.getElementsByName('post_ids[]');
            for (var checkbox of checkboxes) {
                checkbox.checked = this.checked;
            }
        };

        document.querySelectorAll('.reset-post').forEach(function(link) {
            link.onclick = function(e) {
                e.preventDefault();
                if (confirm('Bạn có chắc chắn muốn đặt lại trạng thái xử lý của bài viết này?')) {
                    var form = document.getElementById('reset-processed-form');
                    form.innerHTML = '<?php wp_nonce_field('reset_processed_nonce', 'reset_processed_nonce'); ?><input type="hidden" name="action" value="reset_processed_posts">';
                    var input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'post_ids[]';
                    input.value = this.getAttribute('data-post-id');
                    form.appendChild(input);
                    form.submit();
                }
            };
        });

        document.getElementById('reset-processed-btn').onclick = function() {
            var selected = document.querySelectorAll('input[name="post_ids[]"]:checked');
            if (selected.length === 0) {
                alert('Vui lòng chọn ít nhất một bài viết!');
                return;
            }
            if (confirm('Bạn có chắc chắn muốn đặt lại trạng thái xử lý của các bài viết đã chọn?')) {
                var form = document.getElementById('reset-processed-form');
                form.innerHTML = '<?php wp_nonce_field('reset_processed_nonce', 'reset_processed_nonce'); ?><input type="hidden" name="action" value="reset_processed_posts">';
                selected.forEach(function(checkbox) {
                    var input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'post_ids[]';
                    input.value = checkbox.value;
                    form.appendChild(input);
                });
                form.submit();
            }
        };
    </script>
</div>