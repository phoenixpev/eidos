<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

enum FormErrorCode: string
{
    // Shipped v0.3.0 error codes
    case FormBuilderError = 'form_builder_error';
    case InvalidContextToken = 'invalid_context_token';
    case InvalidTenantContext = 'invalid_tenant_context';
    case OptimisticLockConflict = 'optimistic_lock_conflict';
    case ForbiddenProvider = 'forbidden_provider';
    case ForbiddenLookup = 'forbidden_lookup';
    case ForbiddenUploadField = 'forbidden_upload_field';
    case DraftNotFound = 'draft_not_found';
    case RecordNotFound = 'record_not_found';
    case UploadNotFound = 'upload_not_found';
    case RateLimited = 'rate_limited';
    case FormClosed = 'form_closed';
    case QuotaExceeded = 'quota_exceeded';
    case GuestLinksDisabled = 'guest_link_disabled';
    case GuestLinkConsumed = 'guest_link_consumed';
    case ReviewForbidden = 'review_forbidden';
    case PdfExportDisabled = 'pdf_export_disabled';
    case PartialCaptureDisabled = 'partial_capture_disabled';
    case WebhookSecurityError = 'ssrf_blocked';

    // Edition error codes
    case Unauthenticated = 'unauthenticated';
    case Forbidden = 'forbidden';
    case MissingAbility = 'missing_ability';
    case ContextTokenExpired = 'context_token_expired';
    case PreviewTokenReadOnly = 'preview_token_read_only';
    case ValidationFailed = 'validation_failed';
    case InvalidPayload = 'invalid_payload';
    case PayloadTooLarge = 'payload_too_large';
    case IdempotencyInProgress = 'idempotency_in_progress';
    case IdempotencyPayloadMismatch = 'idempotency_payload_mismatch';
    case FormNotFound = 'form_not_found';
    case UnknownField = 'unknown_field';
    case UnsupportedSchemaFormat = 'unsupported_schema_format';
    case BotCheckFailed = 'bot_check_failed';
    case BotChallengeRequired = 'bot_challenge_required';
    case BotClearanceRequired = 'bot_clearance_required';
    case BotUnavailable = 'bot_unavailable';
    case BotUnavailableClient = 'bot_unavailable_client';
    case AccessLocked = 'access_locked';
    case AccessPasswordInvalid = 'access_password_invalid';
    case InvitationInvalid = 'invitation_invalid';
    case VerificationRequired = 'verification_required';
    case VerificationInvalid = 'verification_invalid';
    case VerificationExpired = 'verification_expired';
    case RevealForbidden = 'reveal_forbidden';
    case MaskInvalid = 'mask_invalid';
    case MaskStale = 'mask_stale';
    case MaskTokenExpired = 'mask_token_expired';
    case UploadMimeNotAllowed = 'upload_mime_not_allowed';
    case RescanNotAllowed = 'rescan_not_allowed';
    case ChecksumMismatch = 'checksum_mismatch';
    case CapacityFull = 'capacity_full';
    case TimerExpired = 'timer_expired';
    case TimerLocked = 'timer_locked';
    case TaskListIncomplete = 'task_list_incomplete';
    case ServerError = 'server_error';
    case MissingBlindIndexKey = 'missing_blind_index_key';

    // E06 Privacy, retention, legal holds, DSR & audited reveal
    case RetentionRunning = 'retention_running';
    case RetentionDisabled = 'retention_disabled';
    case AlreadyReleased = 'already_released';
    case InvalidState = 'invalid_state';
    case PlanExpired = 'plan_expired';
    case PlanChanged = 'plan_changed';
    case SecondApproverRequired = 'second_approver_required';
    case ExportExpired = 'export_expired';
    case ReasonRequired = 'reason_required';
    case ReasonTooShort = 'reason_too_short';
    case AccessLogFailed = 'access_log_failed';

    // Wave 4D — E02 Guest resume, notifications & suppression
    case ResumeSessionSuperseded = 'resume_session_superseded';
    case GuestResumeUnavailable = 'guest_resume_unavailable';
    case Suppressed = 'suppressed';
    case NotResendable = 'not_resendable';

    // Wave 4D — E03 Integrations & delivery
    case BodyUnavailable = 'body_unavailable';
    case EndpointDisabled = 'endpoint_disabled';
    case EndpointConfigManaged = 'endpoint_config_managed';
    case NotCancellable = 'not_cancellable';
    case TooMany = 'too_many';
    case TeamsConnectorRetired = 'teams_connector_retired';
    case TeamsPayloadTooLarge = 'teams_payload_too_large';
    case InvalidDestinationConfig = 'invalid_destination_config';

    // Wave 4E — E07 Additional Fields
    case AddressNotFound = 'address_not_found';
    case AddressProviderUnavailable = 'address_provider_unavailable';
    case GeocoderUnavailable = 'geocoder_unavailable';
    case PaymentAlreadyConsumed = 'payment_already_consumed';
    case PaymentInProgress = 'payment_in_progress';
    case PaymentGatewayError = 'payment_gateway_error';
    case MorphTypeInvalid = 'morph_type_invalid';

    // Wave 4E — E08 Resumable Uploads, Capture & Annotation
    case UploadIncomplete = 'upload_incomplete';
    case SessionNotActive = 'session_not_active';
    case PartsMissing = 'parts_missing';
    case PartSizeInvalid = 'part_size_invalid';
    case AnnotationRenderFailed = 'annotation_render_failed';

    // Wave 4E — E09 Surveys, Quizzes, Capacity & Timers
    case AlreadyExpired = 'already_expired';
    case NoAttemptsLeft = 'no_attempts_left';
    case RetryLater = 'retry_later';
    case AlreadyChecked = 'already_checked';
    case AttemptClosed = 'attempt_closed';
    case PauseLimit = 'pause_limit';
    case NotRunning = 'not_running';
    case NotPaused = 'not_paused';
    case PauseBudgetExhausted = 'pause_budget_exhausted';
    case ExtensionsExhausted = 'extensions_exhausted';

    // Wave 4F — E01 Submissions, workflows, edit/lookup & exports
    case GuardDenied = 'guard_denied';
    case TransitionNotAllowed = 'transition_not_allowed';
    case CommentRequired = 'comment_required';
    case AlreadyDecided = 'already_decided';
    case SelfApprovalForbidden = 'self_approval_forbidden';
    case SubmissionNotProcessed = 'submission_not_processed';
    case SubmissionLocked = 'submission_locked';
    case EditLinkInvalid = 'edit_link_invalid';
    case EditGrantInvalid = 'edit_grant_invalid';
    case EditWindowClosed = 'edit_window_closed';
    case ExportInProgress = 'export_in_progress';
    case ExportFormatUnavailable = 'export_format_unavailable';

    // Wave 4F — E02 Documents & signing
    case DocumentNotReady = 'document_not_ready';
    case EnvelopeChanged = 'envelope_changed';
    case EnvelopeExpired = 'envelope_expired';
    case ConsentRequired = 'consent_required';
    case SigningInProgress = 'signing_in_progress';

    // Wave 4F — E03 OAuth, CRM drivers & offline submissions
    case OauthDisabled = 'oauth_disabled';
    case TokenExchangeFailed = 'token_exchange_failed';
    case OfflineOwnerMismatch = 'offline_owner_mismatch';
    case OfflineNotEnabled = 'offline_not_enabled';
    case OfflineWindowExpired = 'offline_window_expired';
    case MultiSubmitLimit = 'multi_submit_limit';
    case SalesforceAmbiguousExternalId = 'salesforce_ambiguous_external_id';
    case ExternalIdTooLong = 'external_id_too_long';
    case MissingIdValue = 'missing_id_value';

    // Wave 4F — E11/E12 UX, embed, i18n, conflicts, lazy nodes & batching
    case InvalidSignature = 'invalid_signature';
    case OriginNotAllowed = 'origin_not_allowed';
    case EmbedTokenInvalid = 'embed_token_invalid';
    case EmbedSessionExpired = 'embed_session_expired';
    case LocaleNotAvailable = 'locale_not_available';
    case StructureMismatch = 'structure_mismatch';
    case NoConflict = 'no_conflict';
    case SubjectDeleted = 'subject_deleted';
    case NodeNotFound = 'node_not_found';
    case TooManyFields = 'too_many_fields';
    case TooManyValues = 'too_many_values';

    // Wave 4F — E13 Dev tooling, preview-as & AI helpers
    case PreviewForbidden = 'preview_forbidden';
    case PreviewSubjectNotFound = 'preview_subject_not_found';
    case PreviewInvalidTarget = 'preview_invalid_target';
    case PreviewSearchUnavailable = 'preview_search_unavailable';
    case AiNotPermitted = 'ai_not_permitted';
    case AiNotConfigured = 'ai_not_configured';
    case AiSourceBlocked = 'ai_source_blocked';
    case AiSourceEmpty = 'ai_source_empty';
    case AiCapabilityUnsupported = 'ai_capability_unsupported';
    case AiUnavailable = 'ai_unavailable';
    case AiConsentRequired = 'ai_consent_required';
    case ScanPending = 'scan_pending';
    case ScanFailed = 'scan_failed';
    case UploadInvalid = 'upload_invalid';
    case DocumentTooLarge = 'document_too_large';
    case UnsupportedDocumentType = 'unsupported_document_type';
}
