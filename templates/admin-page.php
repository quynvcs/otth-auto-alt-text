<?php
if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="wrap otth-alt-text-wrap">
    <h1 class="wp-heading-inline">Auto Image Attributes</h1>
    <p class="description">Tự động gắn thẻ alt và đổi tên ảnh chuẩn SEO cho từng bài viết.</p>

    <div class="otth-stats-row">
        <div class="otth-stat-card">
            <span class="otth-stat-number"><?php echo esc_html($stats_total); ?></span>
            <span class="otth-stat-label">Tổng bài viết</span>
        </div>
        <div class="otth-stat-card is-processed">
            <span class="otth-stat-number"><?php echo esc_html($stats_processed); ?></span>
            <span class="otth-stat-label">Đã xử lý</span>
        </div>
        <div class="otth-stat-card is-pending">
            <span class="otth-stat-number"><?php echo esc_html($stats_pending); ?></span>
            <span class="otth-stat-label">Chưa xử lý</span>
        </div>
    </div>

    <div id="alt-text-notice" class="otth-notice-area"></div>

    <div class="otth-toolbar">
        <form method="get" class="otth-filter-form">
            <input type="hidden" name="page" value="auto-alt-text">
            <input type="hidden" name="paged" value="<?php echo esc_attr($current_page); ?>">

            <div class="otth-filter-field">
                <label for="status_filter">Trạng thái xử lý</label>
                <select name="status" id="status_filter" onchange="this.form.submit()">
                    <option value="all" <?php selected($filter_status, 'all'); ?>>Tất cả</option>
                    <option value="processed" <?php selected($filter_status, 'processed'); ?>>Đã xử lý</option>
                    <option value="pending" <?php selected($filter_status, 'pending'); ?>>Chưa xử lý</option>
                </select>
            </div>

            <div class="otth-filter-field">
                <label for="publish_filter">Trạng thái bài viết</label>
                <select name="publish" id="publish_filter" onchange="this.form.submit()">
                    <option value="all" <?php selected($filter_publish, 'all'); ?>>Tất cả</option>
                    <option value="publish" <?php selected($filter_publish, 'publish'); ?>>Đã xuất bản</option>
                    <option value="draft" <?php selected($filter_publish, 'draft'); ?>>Bản nháp</option>
                    <option value="pending" <?php selected($filter_publish, 'pending'); ?>>Đang chờ duyệt</option>
                </select>
            </div>

            <?php if ($filter_status !== 'all' || $filter_publish !== 'all') : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=auto-alt-text')); ?>" class="otth-clear-filter">Xóa bộ lọc</a>
            <?php endif; ?>
        </form>

        <span class="otth-total-count"><?php echo esc_html($total_posts); ?> bài viết phù hợp bộ lọc</span>
    </div>

    <div id="alt-text-progress" class="otth-progress" style="display:none;">
        <div class="otth-progress-bar"><div class="otth-progress-bar-fill" id="alt-text-progress-fill"></div></div>
        <p id="alt-text-progress-text"></p>
    </div>

    <form id="alt-text-bulk-form">
        <div class="otth-bulk-bar">
            <label class="otth-select-all-label">
                <input type="checkbox" id="cb-select-all">
                Chọn tất cả trên trang này
            </label>
            <span class="otth-selected-count" id="otth-selected-count">Chưa chọn bài viết nào</span>
            <span class="otth-bulk-bar-actions">
                <button type="submit" class="button button-primary" id="process-selected-btn" disabled>
                    <span class="dashicons dashicons-images-alt2"></span> Xử lý bài viết đã chọn
                </button>
                <button type="button" class="button" id="reset-processed-btn" disabled>
                    <span class="dashicons dashicons-image-rotate"></span> Đặt lại trạng thái đã chọn
                </button>
            </span>
        </div>

        <?php if ($query->have_posts()) : ?>
            <table class="wp-list-table widefat fixed striped otth-table">
                <thead>
                    <tr>
                        <th scope="col" class="manage-column column-cb check-column"></th>
                        <th scope="col">Tiêu đề</th>
                        <th scope="col">Trạng thái xử lý</th>
                        <th scope="col">Trạng thái bài viết</th>
                        <th scope="col">Hình ảnh</th>
                        <th scope="col">Hành động</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($query->have_posts()) : $query->the_post(); ?>
                        <?php $processed = get_post_meta(get_the_ID(), AutoAltTextBasic::META_KEY_PROCESSED, true); ?>
                        <tr data-post-id="<?php echo get_the_ID(); ?>" class="<?php echo $processed ? 'is-processed' : 'is-pending'; ?>">
                            <th scope="row" class="check-column">
                                <input type="checkbox" name="post_ids[]" value="<?php echo get_the_ID(); ?>" <?php echo $processed ? 'data-processed="1"' : ''; ?>>
                            </th>
                            <td class="column-title">
                                <a href="<?php echo get_edit_post_link(); ?>"><?php the_title(); ?></a>
                            </td>
                            <td class="col-status">
                                <?php echo $processed
                                    ? '<span class="otth-badge is-processed">Đã xử lý</span>'
                                    : '<span class="otth-badge is-pending">Chưa xử lý</span>'; ?>
                            </td>
                            <td>
                                <span class="post-status post-status-<?php echo get_post_status(); ?>">
                                    <?php echo get_post_status(); ?>
                                </span>
                            </td>
                            <td class="col-images-count"><?php
                                $count = get_post_meta(get_the_ID(), AutoAltTextBasic::META_KEY_IMAGES_COUNT, true);
                                if ($count === '') {
                                    preg_match_all('/<img[^>]+>/i', get_the_content(), $img_matches);
                                    $count = count($img_matches[0]);
                                }
                                echo esc_html($count ?: '0');
                            ?></td>
                            <td>
                                <span class="row-actions">
                                    <span class="edit"><a href="<?php echo get_edit_post_link(); ?>">Sửa</a> | </span>
                                    <span class="view"><a href="<?php echo get_permalink(); ?>">Xem</a><?php if ($processed) { ?> | </span>
                                    <span class="reset"><a href="#" class="reset-post" data-post-id="<?php echo get_the_ID(); ?>">Reset</a><?php } ?></span>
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
        <?php else : ?>
            <div class="otth-empty-state">
                <p>Không có bài viết nào phù hợp với bộ lọc hiện tại.</p>
            </div>
        <?php endif; ?>
    </form>
</div>
