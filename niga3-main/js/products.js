// jQuery sends the existing PHP-session cookie with each same-origin request.
$(function () {
    const $table = $('#inventoryTableBody');
    const $filter = $('#categoryFilter');
    const $search = $('#searchInput');
    const $form = $('#productForm');
    const modalElement = document.getElementById('addProductModal');
    const productModal = bootstrap.Modal.getOrCreateInstance(modalElement);
    let categories = [];
    let searchTimer;
    let previewUrl = null;

    function showAlert($element, message, type) {
        $element.removeClass('d-none alert-success alert-danger alert-warning')
            .addClass(`alert-${type}`)
            .text(message);
    }

    function clearAlert($element) {
        $element.addClass('d-none').text('');
    }

    function reportRequestError(xhr, fallback) {
        if (xhr.status === 401) {
            window.location.href = 'login.html';
            return;
        }
        showAlert($('#productAlert'), xhr.responseJSON?.message || fallback, 'danger');
    }

    function updateIdentity() {
        $.getJSON('php/data/get_user_session.php')
            .done(function (user) {
                if (!user.authenticated) {
                    window.location.href = 'login.html';
                    return;
                }
                const fullName = `${user.first_name || ''} ${user.last_name || ''}`.trim();
                $('#navUsername').text(fullName || 'User');
                $('#navUserRole').text(user.role || 'Staff');
            })
            .fail(function () {
                window.location.href = 'login.html';
            });
    }

    function loadCategories() {
        return $.getJSON('php/data/get_categories.php')
            .done(function (response) {
                categories = response.categories || [];
                const previousFilter = $filter.val();
                const filterOptions = $('<option>').val('').text('All Categories');
                $filter.empty().append(filterOptions);
                categories.forEach(function (category) {
                    $filter.append($('<option>').val(category.id).text(category.name));
                });
                $filter.val(String(previousFilter || ''));

                const $productCategory = $('#productCategory');
                const selectedCategory = $productCategory.val();
                $productCategory.empty()
                    .append($('<option>').val('').prop('disabled', true).text('Select category...'));
                categories.forEach(function (category) {
                    $productCategory.append($('<option>').val(category.id).text(category.name));
                });
                if (selectedCategory) {
                    $productCategory.val(selectedCategory);
                }
            })
            .fail(function (xhr) {
                reportRequestError(xhr, 'Could not load categories.');
            });
    }

    function currency(value) {
        return Number(value || 0).toLocaleString('en-US', { style: 'currency', currency: 'USD' });
    }

    function imageUrl(path) {
        if (!path) return '';
        const value = String(path).trim();
        if (/^https?:\/\//i.test(value)) {
            try {
                const parsed = new URL(value);
                return ['http:', 'https:'].includes(parsed.protocol) ? parsed.href : '';
            } catch (error) {
                return '';
            }
        }
        return new URL(value.replace(/^\/+/, ''), window.location.href).href;
    }

    function productRow(product) {
        const quantity = Number(product.quantity);
        const minimum = Number(product.min_stock_threshold);
        const lowStock = quantity < minimum;
        const $row = $('<tr>');
        if (lowStock) $row.addClass('table-danger');

        const source = imageUrl(product.image_path);
        const $imageCell = $('<td>');
        if (source) {
            const $image = $('<img>').addClass('product-thumb')
                .attr({ src: source, alt: product.name || 'Product image' });
            $image.on('error', function () {
                $(this).replaceWith($('<span>').addClass('text-muted').text('No image'));
            });
            $imageCell.append($image);
        } else {
            $imageCell.append($('<span>').addClass('text-muted').text('No image'));
        }

        const $nameCell = $('<td>')
            .append($('<div>').addClass('fw-semibold').text(product.name))
            .append($('<div>').addClass('text-muted small text-truncate')
                .css('max-width', '240px').text(product.description || ''));

        const $stockCell = $('<td>').addClass('text-center fw-bold')
            .text(quantity);

        const $status = lowStock
            ? $('<span>').addClass('badge bg-danger').text('LOW STOCK')
            : $('<span>').addClass('badge bg-success').text('In Stock');

        const $actions = $('<td>').addClass('text-end text-nowrap')
            .append($('<button type="button">').addClass('btn btn-sm btn-outline-primary me-1 edit-product')
                .attr('aria-label', `Edit ${product.name}`).text('Edit').data('product', product))
            .append($('<button type="button">').addClass('btn btn-sm btn-outline-danger delete-product')
                .attr('aria-label', `Delete ${product.name}`).text('Delete').data('product', product));

        return $row
            .append($imageCell)
            .append($('<td>').addClass('fw-semibold font-monospace').text(product.sku))
            .append($nameCell)
            .append($('<td>').append($('<span>').addClass('badge badge-category').text(product.category_name || '')))
            .append($('<td>').addClass('text-end').text(currency(product.unit_price)))
            .append($stockCell)
            .append($('<td>').addClass('text-center').text(minimum))
            .append($('<td>').addClass('text-end').text(currency(quantity * Number(product.unit_price))))
            .append($('<td>').append($status))
            .append($actions);
    }

    function loadProducts() {
        $table.html('<tr><td colspan="10" class="text-center text-muted py-4">Loading products...</td></tr>');
        return $.getJSON('php/data/get_products.php', {
            search: $search.val().trim(),
            category_id: $filter.val()
        }).done(function (response) {
            const products = response.products || [];
            $table.empty();
            if (!products.length) {
                $table.append($('<tr>').append(
                    $('<td colspan="10">').addClass('text-center text-muted py-4')
                        .text('No products match your search.')
                ));
            } else {
                products.forEach(product => $table.append(productRow(product)));
            }

            $('#visibleCount').text(`${products.length} item${products.length === 1 ? '' : 's'} shown`);
            $('#kpiTotalProducts').text(products.length);
            $('#kpiTotalValuation').text(currency(products.reduce(
                (total, product) => total + Number(product.unit_price) * Number(product.quantity), 0
            )));
            $('#kpiLowStock').text(products.filter(
                product => Number(product.quantity) < Number(product.min_stock_threshold)
            ).length);
        }).fail(function (xhr) {
            $table.empty().append($('<tr>').append(
                $('<td colspan="10">').addClass('text-center text-danger py-4')
                    .text(xhr.responseJSON?.message || 'Could not load products. Check your connection and try again.')
            ));
            reportRequestError(xhr, 'Could not load products. Check your connection and try again.');
        });
    }

    function resetProductForm() {
        $form[0].reset();
        $('#productId').val('');
        $('#addProductModalLabel').text('Add New Inventory Product');
        $('#productImagePreview').addClass('d-none').removeAttr('src');
        clearAlert($('#productFormAlert'));
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }
    }

    $('#addProductButton').on('click', function () {
        resetProductForm();
        loadCategories().always(() => productModal.show());
    });

    $table.on('click', '.edit-product', function () {
        const product = $(this).data('product');
        resetProductForm();
        $('#addProductModalLabel').text('Edit Inventory Product');
        $('#productId').val(product.id);
        $('#productName').val(product.name);
        $('#productSku').val(product.sku);
        $('#productCategory').val(String(product.category_id));
        $('#productDescription').val(product.description || '');
        $('#productPrice').val(product.unit_price);
        $('#productStock').val(product.quantity);
        $('#productMinStock').val(product.min_stock_threshold);
        const source = imageUrl(product.image_path);
        if (source) $('#productImagePreview').attr('src', source).removeClass('d-none');
        loadCategories().always(() => productModal.show());
    });

    $('#productImage').on('change', function () {
        const file = this.files && this.files[0];
        if (!file) return;
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = URL.createObjectURL(file);
        $('#productImagePreview').attr('src', previewUrl).removeClass('d-none');
    });

    $form.on('submit', function (event) {
        event.preventDefault();
        clearAlert($('#productFormAlert'));
        const formData = new FormData(this);
        const $submit = $('#productForm button[type="submit"]').prop('disabled', true);

        $.ajax({
            url: 'php/ac/save_product.php',
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json'
        }).done(function (response) {
            productModal.hide();
            showAlert($('#productAlert'), response.message, 'success');
            loadCategories().always(loadProducts);
        }).fail(function (xhr) {
            showAlert($('#productFormAlert'), xhr.responseJSON?.message || 'Could not save product.', 'danger');
        }).always(function () {
            $submit.prop('disabled', false);
        });
    });

    $table.on('click', '.delete-product', function () {
        const product = $(this).data('product');
        if (!window.confirm(`Delete "${product.name}"? This cannot be undone.`)) return;

        $.ajax({
            url: 'php/ac/delete_product.php',
            method: 'POST',
            dataType: 'json',
            data: { id: product.id }
        }).done(function (response) {
            showAlert($('#productAlert'), response.message, 'success');
            loadProducts();
        }).fail(function (xhr) {
            reportRequestError(xhr, 'Could not delete product.');
        });
    });

    $search.on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(loadProducts, 250);
    });
    $filter.on('change', loadProducts);
    $('#exportExcelBtn').on('click', function () {
        const params = new URLSearchParams({
            search: $search.val().trim(),
            category_id: $filter.val() || ''
        });
        window.location.href = `php/data/export_inventory_excel.php?${params.toString()}`;
    });
    $(modalElement).on('hidden.bs.modal', resetProductForm);

    updateIdentity();
    loadCategories().always(loadProducts);
});
