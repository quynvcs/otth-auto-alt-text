(function () {
    function ajaxRequest(action, postId) {
        var body = new URLSearchParams();
        body.set('action', action);
        body.set('nonce', otthAltText.nonce);
        body.set('post_id', postId);

        return fetch(otthAltText.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (response) {
            return response.json();
        });
    }

    function getRow(postId) {
        return document.querySelector('tr[data-post-id="' + postId + '"]');
    }

    function markProcessed(postId, imagesCount) {
        var row = getRow(postId);
        if (!row) return;

        row.classList.remove('is-pending');
        row.classList.add('is-processed');
        row.querySelector('.col-status').innerHTML = '<span class="otth-badge is-processed">Đã xử lý</span>';
        row.querySelector('.col-images-count').textContent = imagesCount;

        var checkbox = row.querySelector('input[name="post_ids[]"]');
        if (checkbox) checkbox.setAttribute('data-processed', '1');

        var rowActions = row.querySelector('.row-actions');
        if (rowActions && !rowActions.querySelector('.reset-post')) {
            var resetSpan = document.createElement('span');
            resetSpan.className = 'reset';
            resetSpan.innerHTML = ' | <a href="#" class="reset-post" data-post-id="' + postId + '">Reset</a>';
            rowActions.appendChild(resetSpan);
            bindResetLink(resetSpan.querySelector('.reset-post'));
        }
    }

    function markReset(postId) {
        var row = getRow(postId);
        if (!row) return;

        row.classList.remove('is-processed');
        row.classList.add('is-pending');
        row.querySelector('.col-status').innerHTML = '<span class="otth-badge is-pending">Chưa xử lý</span>';

        var checkbox = row.querySelector('input[name="post_ids[]"]');
        if (checkbox) checkbox.removeAttribute('data-processed');

        var resetLink = row.querySelector('.reset-post');
        if (resetLink) resetLink.closest('.reset').remove();
    }

    function setProgress(percent, text) {
        var box = document.getElementById('alt-text-progress');
        var textEl = document.getElementById('alt-text-progress-text');
        var fillEl = document.getElementById('alt-text-progress-fill');
        if (!box || !textEl || !fillEl) return;

        if (text === null) {
            box.style.display = 'none';
            fillEl.style.width = '0%';
            return;
        }
        box.style.display = '';
        fillEl.style.width = percent + '%';
        textEl.textContent = text;
    }

    function showNotice(message, type) {
        var notice = document.getElementById('alt-text-notice');
        if (!notice) return;
        notice.innerHTML = '<div class="notice notice-' + (type || 'success') + ' is-dismissible"><p>' + message + '</p></div>';
    }

    function getCheckedBoxes() {
        return Array.prototype.slice.call(document.querySelectorAll('input[name="post_ids[]"]:checked'));
    }

    function updateSelectionUI() {
        var checked = getCheckedBoxes();
        var countEl = document.getElementById('otth-selected-count');
        var processBtn = document.getElementById('process-selected-btn');
        var resetBtn = document.getElementById('reset-processed-btn');

        if (countEl) {
            countEl.textContent = checked.length === 0
                ? 'Chưa chọn bài viết nào'
                : 'Đã chọn ' + checked.length + ' bài viết';
        }
        if (processBtn) processBtn.disabled = checked.length === 0;
        if (resetBtn) resetBtn.disabled = checked.length === 0;

        var allBoxes = document.getElementsByName('post_ids[]');
        var selectAll = document.getElementById('cb-select-all');
        if (selectAll) {
            selectAll.checked = allBoxes.length > 0 && checked.length === allBoxes.length;
        }
    }

    function setBulkButtonsDisabled(disabled) {
        var processBtn = document.getElementById('process-selected-btn');
        var resetBtn = document.getElementById('reset-processed-btn');
        if (processBtn) processBtn.disabled = disabled || getCheckedBoxes().length === 0;
        if (resetBtn) resetBtn.disabled = disabled || getCheckedBoxes().length === 0;
    }

    function processQueueSequentially(postIds, onEach, onDone) {
        var index = 0;

        function next() {
            if (index >= postIds.length) {
                onDone();
                return;
            }
            var postId = postIds[index];
            index++;
            onEach(postId, index, postIds.length).then(next);
        }

        next();
    }

    function bindResetLink(link) {
        if (!link || link.dataset.bound) return;
        link.dataset.bound = '1';
        link.addEventListener('click', function (e) {
            e.preventDefault();
            var postId = link.getAttribute('data-post-id');
            if (!confirm('Bạn có chắc chắn muốn đặt lại trạng thái xử lý của bài viết này?')) return;

            ajaxRequest('otth_reset_post', postId).then(function (res) {
                if (res.success) {
                    markReset(postId);
                    updateSelectionUI();
                    showNotice('Đặt lại trạng thái thành công!', 'success');
                } else {
                    showNotice((res.data && res.data.message) || 'Có lỗi xảy ra', 'error');
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var selectAll = document.getElementById('cb-select-all');
        if (selectAll) {
            selectAll.addEventListener('click', function () {
                document.getElementsByName('post_ids[]').forEach(function (checkbox) {
                    checkbox.checked = selectAll.checked;
                });
                updateSelectionUI();
            });
        }

        document.addEventListener('change', function (e) {
            if (e.target && e.target.name === 'post_ids[]') {
                updateSelectionUI();
            }
        });

        document.querySelectorAll('.reset-post').forEach(bindResetLink);
        updateSelectionUI();

        var bulkForm = document.getElementById('alt-text-bulk-form');
        if (bulkForm) {
            bulkForm.addEventListener('submit', function (e) {
                e.preventDefault();

                var checked = getCheckedBoxes();
                if (checked.length === 0) return;

                var skippedAlreadyProcessed = checked.filter(function (cb) {
                    return cb.hasAttribute('data-processed');
                }).length;

                var postIds = checked
                    .filter(function (cb) { return !cb.hasAttribute('data-processed'); })
                    .map(function (cb) { return cb.value; });

                if (postIds.length === 0) {
                    showNotice('Tất cả bài viết đã chọn đều đã được xử lý trước đó.', 'warning');
                    return;
                }

                var successCount = 0;
                var errorCount = 0;

                setBulkButtonsDisabled(true);
                setProgress(0, 'Đang xử lý 0/' + postIds.length + ' bài viết...');

                processQueueSequentially(postIds, function (postId, doneCount, total) {
                    return ajaxRequest('otth_process_post', postId).then(function (res) {
                        if (res.success) {
                            if (!res.data.skipped) {
                                markProcessed(postId, res.data.images_count);
                                successCount++;
                            }
                        } else {
                            errorCount++;
                        }
                        setProgress(Math.round((doneCount / total) * 100), 'Đang xử lý ' + doneCount + '/' + total + ' bài viết...');
                    });
                }, function () {
                    setProgress(0, null);
                    setBulkButtonsDisabled(false);
                    updateSelectionUI();

                    var msg = 'Đã xử lý xong ' + successCount + '/' + postIds.length + ' bài viết.';
                    if (skippedAlreadyProcessed > 0) {
                        msg += ' (' + skippedAlreadyProcessed + ' bài đã bỏ qua vì đã xử lý trước đó)';
                    }
                    if (errorCount > 0) {
                        msg += ' ' + errorCount + ' bài lỗi.';
                    }
                    showNotice(msg, errorCount > 0 ? 'warning' : 'success');
                });
            });
        }

        var resetBtn = document.getElementById('reset-processed-btn');
        if (resetBtn) {
            resetBtn.addEventListener('click', function () {
                var checked = getCheckedBoxes();
                if (checked.length === 0) return;

                if (!confirm('Bạn có chắc chắn muốn đặt lại trạng thái xử lý của các bài viết đã chọn?')) return;

                var postIds = checked.map(function (cb) { return cb.value; });

                setBulkButtonsDisabled(true);
                setProgress(0, 'Đang đặt lại 0/' + postIds.length + ' bài viết...');

                processQueueSequentially(postIds, function (postId, doneCount, total) {
                    return ajaxRequest('otth_reset_post', postId).then(function (res) {
                        if (res.success) markReset(postId);
                        setProgress(Math.round((doneCount / total) * 100), 'Đang đặt lại ' + doneCount + '/' + total + ' bài viết...');
                    });
                }, function () {
                    setProgress(0, null);
                    setBulkButtonsDisabled(false);
                    updateSelectionUI();
                    showNotice('Đặt lại trạng thái thành công!', 'success');
                });
            });
        }
    });
})();
