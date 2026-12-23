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

    'upload' => [
        'invalid' => 'This upload could not be found. Please upload it again.',
        'expired' => 'This file expired. Please upload it again.',
        'scan_pending' => 'This file is still being checked. Please wait a moment and try again.',
        'scan_failed' => 'This file could not be checked for viruses. Please retry the check or upload again.',
        'rejected' => 'This file was rejected and cannot be uploaded. Please choose a different file.',
        'unscannable' => 'This file cannot be checked for viruses. Please upload a different file.',
        'infected' => 'This file was blocked because a threat was detected.',
        'duration_exceeded' => 'This recording exceeds the maximum allowed duration.',
        'duration_too_short' => 'This recording is shorter than the minimum required duration.',
        'incomplete' => 'This upload is not yet complete.',
        'session_not_active' => 'This upload session is no longer active.',
        'parts_missing' => 'One or more upload parts are missing.',
        'part_size_invalid' => 'One or more upload parts have an invalid size.',
    ],

    'access' => [
        'locked' => 'This form is currently locked.',
        'invitation_resend_disabled' => 'Self-service invitation resend is not enabled for this form.',
        'invitation_resent' => "If that address is on the invitation list, we've sent a new link.",
    ],

    'bot_detection' => [
        'blocked' => 'Bot verification failed. Please try again.',
        'challenge_required' => 'Additional verification is required to continue.',
        'expired' => 'Your verification expired. Please try again.',
        'token_required' => 'Please complete the security check to continue.',
        'unavailable' => 'Verification service is temporarily unavailable. Please try again shortly.',
        'unavailable_client' => 'Could not load the security check. Please disable blockers or try again.',
        'disclosure' => [
            'recaptcha' => 'This site is protected by reCAPTCHA and the Google Privacy Policy and Terms of Service apply.',
        ],
    ],

    'errors' => [
        'unauthenticated' => 'Your session has expired. Please sign in again.',
        'csrf_token_mismatch' => 'Your session has expired. Please refresh and try again.',
        'context_user_mismatch' => 'Your account changed while this form was open. Please reload before continuing.',
        'access_locked' => 'This form is currently locked.',
        'unknown_field' => 'The requested field could not be found.',
        'invalid_context_token' => 'The form context token is invalid or has expired.',
        'context_token_expired' => 'The form context token has expired and can no longer be refreshed.',
        'preview_token_read_only' => 'Preview tokens are read-only and cannot access this endpoint.',
        'invalid_tenant_context' => 'A valid tenant context is required for this form.',
        'forbidden_provider' => 'You are not allowed to query options for this field.',
        'forbidden_lookup' => 'You are not allowed to run lookups for this field.',
        'forbidden_upload_field' => 'You are not allowed to upload files for this field.',
        'draft_not_found' => 'The requested draft could not be found.',
        'record_not_found' => 'The requested record could not be found.',
        'upload_not_found' => 'The requested upload could not be found.',
        'rescan_not_allowed' => 'This upload cannot be rescanned in its current state.',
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
        'review_not_found' => 'The requested review comment could not be found.',
        'partial_capture_disabled' => 'Partial submission capture is not enabled for this form.',
        'mcp_disabled' => 'The MCP server endpoint is not enabled.',
        'mcp_unauthenticated' => 'Authentication is required to access the MCP endpoint.',
        'mcp_payload_too_large' => 'The MCP request body exceeds the maximum allowed size.',
        'mcp_parse_error' => 'Invalid JSON payload.',
        'mcp_invalid_request' => 'Invalid JSON-RPC 2.0 request.',
        'mcp_method_not_found' => 'The requested MCP method was not found.',
        'mcp_invalid_params' => 'Invalid parameters for the requested MCP tool.',
        'mcp_form_not_exposed' => 'The requested form is not found or not exposed to MCP.',
        'mcp_field_not_queryable' => 'Options cannot be queried for the requested field.',
        'mcp_internal_error' => 'An internal error occurred while processing the MCP request.',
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
        'form_closed' => 'This form is not currently accepting submissions.',
        'quota_exceeded' => 'This form has reached its maximum number of submissions.',
    ],

    'resume' => [
        'link_sent' => 'If you can continue this form by email, we have sent a link to your address.',
        'link_resent' => 'If matching saved progress exists, we have sent a fresh resume link.',
        'superseded' => 'This form session has been superseded by a newer resume link.',
        'unavailable' => 'Guest save-and-resume is not enabled for this form.',
        'invalid_link' => 'This resume link is invalid, expired, or has already been used.',
        'confirm_title' => 'Continue your saved form',
        'confirm_button' => 'Continue to form',
    ],

    'notifications' => [
        'unsubscribed' => 'You have been unsubscribed from reminder emails.',
        'invalid_unsubscribe_link' => 'This unsubscribe link is invalid or has expired.',
        'suppressed' => 'This recipient is currently suppressed and cannot receive this notification.',
        'not_resendable' => 'This notification cannot be resent.',
        'receipt_subject' => 'We received your submission (:reference)',
    ],

    'integrations' => [
        'body_unavailable' => 'The stored delivery payload is no longer available.',
        'endpoint_disabled' => 'This destination endpoint is disabled.',
        'endpoint_config_managed' => 'This endpoint is config-managed. Rotate its secret via environment variables.',
        'not_cancellable' => 'This delivery cannot be cancelled in its current state.',
        'too_many' => 'A maximum of :max deliveries may be replayed in a single request.',
        'teams_connector_retired' => 'Office 365 incoming webhook connectors are retired. Use a Microsoft Teams Workflows URL instead.',
        'teams_payload_too_large' => 'The Teams Adaptive Card payload exceeds the maximum allowed size.',
        'invalid_destination_config' => 'The destination configuration is invalid.',
    ],

    'logic' => [
        'repeater_count_mismatch' => 'This section must contain exactly :expected item(s); found :actual.',
        'server_condition_forbidden' => 'You are not allowed to evaluate one or more requested conditions.',
        'server_condition_limit' => 'A maximum of :max condition keys may be evaluated per request.',
        'condition_cycle' => 'A circular condition dependency was detected.',
    ],

    'validation' => [
        'phone' => [
            'invalid' => 'Enter a valid phone number.',
            'country' => 'Enter a phone number from an allowed country.',
            'type' => 'Enter a supported phone number type.',
        ],
        'unit' => [
            'invalid' => 'Enter a valid numeric value and unit.',
            'below_absolute_zero' => 'Temperature cannot be below absolute zero.',
            'min' => 'The :attribute must be at least :min :unit.',
            'max' => 'The :attribute must not exceed :max :unit.',
        ],
        'morph' => [
            'invalid_type' => 'Select a valid type and record.',
        ],
        'coordinates' => [
            'invalid' => 'Enter valid latitude and longitude coordinates.',
            'out_of_bounds' => 'The selected location is outside the allowed area.',
        ],
        'payment' => [
            'amount_invalid' => 'The payment amount could not be calculated.',
            'not_settled' => 'Complete payment before submitting this form.',
            'amount_mismatch' => 'The payment amount no longer matches your form total.',
            'already_consumed' => 'This payment has already been used for another submission.',
        ],
        'code' => [
            'invalid_json' => 'Enter valid JSON.',
            'invalid_yaml' => 'Enter valid YAML.',
            'invalid_xml' => 'Enter valid XML without DOCTYPE or ENTITY declarations.',
        ],
        'recurrence' => [
            'invalid' => 'Enter a valid recurrence rule.',
        ],
        'annotation' => [
            'invalid' => 'The image annotation data is invalid.',
            'render_failed' => 'The annotated image could not be processed.',
        ],
        'choice' => [
            'other_required' => 'Please specify a value for "Other".',
            'exclusive_conflict' => 'The selected option cannot be combined with other options.',
        ],
    ],

    'capacity' => [
        'full' => 'This option is no longer available.',
        'waitlist_available' => 'This option is full. You can join the waitlist instead.',
        'hold_expired' => 'Your reservation expired. Please select again.',
    ],

    'quiz' => [
        'no_attempts_left' => 'You have no attempts remaining for this quiz.',
        'retry_later' => 'Please wait before starting another attempt.',
        'already_checked' => 'This answer has already been checked.',
        'attempt_closed' => 'This quiz attempt is closed.',
        'forbidden_result' => 'You are not allowed to view this quiz result.',
    ],

    'timer' => [
        'expired' => 'The time limit for this form has expired.',
        'already_expired' => 'This timer has already expired.',
        'locked' => 'This timed form is locked because the time limit has expired.',
        'pause_limit' => 'You have reached the maximum number of pauses.',
        'not_running' => 'The timer is not currently running.',
        'not_paused' => 'The timer is not currently paused.',
        'pause_budget_exhausted' => 'Your pause budget has been exhausted.',
        'extensions_exhausted' => 'No further time extensions are available.',
    ],
];
