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
        'offline' => 'Offline — saved locally',
        'error' => 'Could not save changes',
        'restore_title' => 'You have unsaved changes from an earlier session.',
        'restore' => 'Restore',
        'discard' => 'Discard',
    ],

    'receipt' => [
        'queued_title' => 'Submission received',
        'queued_message' => 'Your submission has been queued for processing.',
        'scheduled_message' => 'Your submission has been scheduled for processing.',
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
        'forbidden_inline_field' => 'You are not allowed to modify this field.',
        'bulk_no_records' => 'Select at least one record to update.',
        'bulk_too_many_records' => 'You can update at most :max records at a time.',
        'bulk_invalid_record_id' => 'One or more selected record identifiers are invalid.',
        'bulk_no_fields' => 'Choose at least one field to update or clear.',
        'bulk_invalid_mode' => 'Invalid bulk edit mode for field :field.',
        'bulk_invalid_field' => 'You are not allowed to bulk edit field :field.',
        'chain_invalid_step' => 'The requested form step cannot be submitted out of order.',
        'block_max_instances' => 'The :block block may only be added :max time(s).',
        'block_invalid_type' => 'The selected block type is invalid or not allowed.',
        'templates_disabled' => 'Templates are not enabled for this form.',
        'template_not_found' => 'The requested template could not be found.',
        'templates_shared_disabled' => 'Shared templates are not enabled for this form.',
        'templates_limit_reached' => 'Maximum number of templates (:max) reached for this form.',
        'revisions_disabled' => 'Revisions are not enabled for this form.',
        'revision_not_found' => 'The requested revision could not be found.',
        'submission_not_found' => 'The requested submission could not be found.',
        'pdf_export_disabled' => 'PDF export is not enabled for this form.',
        'pdf_driver_not_configured' => 'PDF export driver is not configured.',
        'pdf_render_failed' => 'The PDF could not be generated. Please try again.',
        'pdf_too_large' => 'The generated PDF exceeds the maximum allowed size.',
        'spam_verification_failed' => 'The spam verification check could not be completed. Please try again.',
        'invalid_schema_definition' => 'The stored form schema definition is invalid.',
        'image_aspect_ratio' => 'The image aspect ratio must be :ratio.',
        'invalid_signature' => 'The provided signature payload is invalid.',
        'media_adapter_unavailable' => 'The requested media adapter is not available.',
        'form_closed' => 'This form is not currently accepting submissions.',
        'quota_exceeded' => 'This form has reached its maximum number of submissions.',
        'guest_link_disabled' => 'Guest links are not enabled for this form.',
        'guest_link_consumed' => 'This guest link has already been used.',
        'guest_link_invalid' => 'This guest link is invalid or has expired.',
        'handoff_invalid' => 'This draft handoff link is invalid or has expired.',
        'handoff_forbidden' => 'You are not allowed to access this draft handoff.',
        'review_forbidden' => 'You are not allowed to review this form.',
        'partial_capture_disabled' => 'Partial submission capture is not enabled for this form.',
    ],

    'deferred_errors' => [
        'processing_failed' => 'The submission could not be processed.',
        'optimistic_lock_conflict' => 'This record was updated by someone else. Please reload and try again.',
        'payload_verification_failed' => 'The submission payload could not be verified.',
        'record_not_found' => 'The requested record could not be found.',
        'validation_failed' => 'The submission could not be validated.',
        'destination_failed' => 'The submission could not be delivered to its destination.',
        'invalid_form' => 'The form could not be processed.',
        'max_attempts_exceeded' => 'The submission failed after the maximum number of attempts.',
        'dispatch_failed' => 'The submission could not be queued for processing.',
    ],
];
