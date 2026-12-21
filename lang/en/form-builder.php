<?php

declare(strict_types=1);

return [
    'actions' => [
        'submit' => 'Submit',
        'save_draft' => 'Save draft',
        'discard_draft' => 'Discard draft',
        'cancel' => 'Cancel',
        'reset' => 'Reset',
        'next_step' => 'Next',
        'previous_step' => 'Back',
        'confirm' => 'Confirm',
        'loading' => 'Submitting...',
    ],

    'autosave' => [
        'saving' => 'Saving changes...',
        'saved' => 'All changes saved',
        'error' => 'Could not save changes',
        'restore_title' => 'You have unsaved changes from an earlier session.',
        'restore' => 'Restore',
        'discard' => 'Discard',
    ],

    'modal' => [
        'unsaved_changes_title' => 'Unsaved changes',
        'unsaved_changes_description' => 'You have unsaved changes. Are you sure you want to leave and discard them?',
        'keep_editing' => 'Keep editing',
        'discard_and_close' => 'Discard and close',
    ],

    'empty' => [
        'no_options' => 'No options found.',
        'waiting_dependency' => 'Select a parent option first.',
        'load_more' => 'Load more',
        'add_item' => 'Add item',
        'remove_item' => 'Remove item',
        'empty_repeater' => 'No items added yet.',
    ],

    'lookup' => [
        'not_found' => 'No matching record found.',
    ],

    'warnings' => [
        'acknowledge_required' => 'Please acknowledge the warnings before proceeding.',
    ],

    'errors' => [
        'invalid_context_token' => 'The form context token is invalid or has expired.',
        'invalid_tenant_context' => 'A valid tenant context is required for this form.',
        'forbidden_provider' => 'You are not allowed to query options for this field.',
        'forbidden_lookup' => 'You are not allowed to run lookups for this field.',
        'forbidden_upload_field' => 'You are not allowed to upload files for this field.',
        'draft_not_found' => 'The requested draft could not be found.',
        'record_not_found' => 'The requested record could not be found.',
        'upload_not_found' => 'The requested upload could not be found.',
        'optimistic_lock' => 'This record was updated by someone else. Please reload and try again.',
        'rate_limited' => 'Too many requests. Please wait a moment and try again.',
        'upload_failed' => 'The file could not be uploaded.',
        'invalid_option' => 'The selected option is invalid.',
    ],
];
