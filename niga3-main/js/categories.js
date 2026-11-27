// Runs after the page has loaded and sets up all category actions.
$(function () {
    // These are the main page elements used by the category screens.
    const $table = $('#categoryTableBody');
    const $form = $('#categoryForm');
    const modalElement = document.getElementById('categoryModal');
    const categoryModal = bootstrap.Modal.getOrCreateInstance(modalElement);

    // Shows a success or error message in the selected alert area.
    function showAlert($element, message, type) {
        $element.removeClass('d-none alert-success alert-danger alert-warning')
            .addClass(`alert-${type}`)
            .text(message);
    }

    function clearAlert($element) {
        // Hides an alert and removes its old text.
        $element.addClass('d-none').text('');
    }

    // Handles common request failures, including an expired login.
    function reportRequestError(xhr, fallback) {
        if (xhr.status === 401) {
            window.location.href = 'login.html';
            return;
        }
        showAlert($('#categoryAlert'), xhr.responseJSON?.message || fallback, 'danger');
    }

    // Loads the signed-in person's name and role for the navigation header.
    function loadIdentity() {
        $.getJSON('php/data/get_user_session.php')
            .done(function (user) {
                if (!user.authenticated) {
                    window.location.href = 'login.html';
                    return;
                }
                const fullName = `${user.first_name || ''} ${user.last_name || ''}`.trim();
                $('#navFullName').text(fullName || 'User');
                $('#navUserRole').text(user.role || 'Staff');
            })
            .fail(function () {
                window.location.href = 'login.html';
            });
    }

    // Gets the category list and redraws the table with the latest data.
    function loadCategories() {
        // Shows a loading row while the category request is in progress.
        $table.html('<tr><td colspan="4" class="text-center text-muted py-4">Loading categories...</td></tr>');
        $.getJSON('php/data/get_categories.php')
            .done(function (response) {
                const categories = response.categories || [];
                // Updates the category count shown above the table.
                $('#categoryCount').text(`${categories.length} categor${categories.length === 1 ? 'y' : 'ies'}`);
                $table.empty();
                // Displays a helpful message when there are no categories to show.
                if (!categories.length) {
                    $table.append($('<tr>').append(
                        $('<td colspan="4">').addClass('text-center text-muted py-4')
                            .text('No categories have been added yet.')
                    ));
                    return;
                }

                // Creates a table row for each category and adds its action buttons.
                categories.forEach(function (category) {
                    const $actions = $('<td>').addClass('text-end text-nowrap')
                        .append($('<button type="button">').addClass('btn btn-sm btn-outline-primary me-1 edit-category')
                            .text('Edit').data('category', category))
                        .append($('<button type="button">').addClass('btn btn-sm btn-outline-danger delete-category')
                            .text('Delete').data('category', category));
                    $table.append($('<tr>')
                        .append($('<td>').addClass('fw-semibold').text(category.name))
                        .append($('<td>').text(category.description || ''))
                        .append($('<td>').addClass('text-center').text(category.product_count))
                        .append($actions));
                });
            })
            .fail(function (xhr) {
                // Replaces the table contents with an error and handles unauthorized sessions.
                $table.empty().append($('<tr>').append(
                    $('<td colspan="4">').addClass('text-center text-danger py-4')
                        .text(xhr.responseJSON?.message || 'Could not load categories.')
                ));
                reportRequestError(xhr, 'Could not load categories.');
            });
    }

    // Clears the form and sets it back to add-category mode.
    function resetForm() {
        $form[0].reset();
        $('#categoryId').val('');
        $('#categoryModalTitle').text('Add Category');
        clearAlert($('#categoryFormAlert'));
    }

    // Opens a blank add-category form when the Add button is clicked.
    $('#addCategoryButton').on('click', function () {
        resetForm();
        categoryModal.show();
    });

    // Opens the form in edit mode and fills it with the selected category.
    $table.on('click', '.edit-category', function () {
        const category = $(this).data('category');
        resetForm();
        $('#categoryModalTitle').text('Edit Category');
        $('#categoryId').val(category.id);
        $('#categoryName').val(category.name);
        $('#categoryDescription').val(category.description || '');
        categoryModal.show();
    });

    // Sends the form contents to create or update a category.
    $form.on('submit', function (event) {
        // Stops the browser from refreshing the page during form submission.
        event.preventDefault();
        clearAlert($('#categoryFormAlert'));
        // Prevents duplicate submissions while the save request is running.
        const $submit = $('#saveCategoryButton').prop('disabled', true);

        $.ajax({
            url: 'php/ac/save_category.php',
            method: 'POST',
            data: $form.serialize(),
            dataType: 'json'
        }).done(function (response) {
            // Closes the form, confirms the save, and refreshes the table.
            categoryModal.hide();
            showAlert($('#categoryAlert'), response.message, 'success');
            loadCategories();
        }).fail(function (xhr) {
            // Keeps the form open and explains why the save did not work.
            showAlert($('#categoryFormAlert'), xhr.responseJSON?.message || 'Could not save category.', 'danger');
        }).always(function () {
            // Enables the save button again after the request finishes.
            $submit.prop('disabled', false);
        });
    });

    // Deletes the selected category after the user confirms it.
    $table.on('click', '.delete-category', function () {
        const category = $(this).data('category');
        if (!window.confirm(`Delete category "${category.name}"?`)) return;

        $.ajax({
            url: 'php/ac/delete_category.php',
            method: 'POST',
            data: { id: category.id },
            dataType: 'json'
        }).done(function (response) {
            // Confirms the deletion and refreshes the category list.
            showAlert($('#categoryAlert'), response.message, 'success');
            loadCategories();
        }).fail(function (xhr) {
            // Reports the deletion error or redirects expired sessions to login.
            reportRequestError(xhr, 'Could not delete category.');
        });
    });

    // Clears the form after the modal closes so it is ready for next time.
    $(modalElement).on('hidden.bs.modal', resetForm);

    // Loads the header identity and category table when the page opens.
    loadIdentity();
    loadCategories();
});
