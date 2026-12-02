<?php

// Isolated staging/testing switches; never enable in production until all
// financial entry points share the same gate and client contract.
return [
    'completed_cash_refund' => env('WATER_CANDIDATE_COMPLETED_CASH_REFUND', false),
    // Empty by default. Reviewed deployment must provision external Ed25519 public keys only.
    'refund_source_public_keys' => \App\Services\RefundSourceSignatureVerifier::configuredPublicKeys(
        env('WATER_REFUND_SOURCE_PUBLIC_KEYS_JSON', '{}')),
    // Separate current trust roots for collection settlement evidence; no refund key fallback.
    'settlement_source_public_keys' => \App\Services\CollectionSettlementSignature::configuredPublicKeys(
        env('WATER_SETTLEMENT_SOURCE_PUBLIC_KEYS_JSON', '{}')),
    // Enable only with a provisioned isolated issuer and signed settlement transport.
    'signed_collection_settlements' => in_array(env('APP_ENV'), ['testing','staging'], true)
        && env('WATER_CANDIDATE_SIGNED_COLLECTION_SETTLEMENTS', false) === true,
    // Pilot until every ordinary cash entry and atomic execution boundary is migrated.
    'independent_cash_receipts' => in_array(env('APP_ENV'), ['testing','staging'], true)
        && env('WATER_CANDIDATE_INDEPENDENT_CASH_RECEIPTS', false) === true,
    // Read-only archive: issuer => SHA-256 of raw public key => canonical base64 public key.
    // Deployment-controlled; never sufficient to establish current trust or authorize a posting.
    'refund_source_archived_public_keys' => \App\Services\RefundSourceSignatureVerifier::configuredArchivedKeys(
        env('WATER_REFUND_SOURCE_ARCHIVED_PUBLIC_KEYS_JSON', '{}')),
    'close_privilege_public_keys' => \App\Services\FinancialPrivilegeEvidenceBundle::configuredPublicKeys(
        env('WATER_CLOSE_PRIVILEGE_PUBLIC_KEYS_JSON', '{}')),
    'active_held_release' => env('WATER_CANDIDATE_ACTIVE_HELD_RELEASE', false),
    'invoices' => env('WATER_CANDIDATE_INVOICES', false),
    // Fixed HTTPS endpoint on separately deployed source verifier; never a caller-supplied URL.
    'reading_invoice_authority_url' => env('WATER_READING_INVOICE_AUTHORITY_URL'),
    // Only the read-only web authentication worker holds the signing key.
    // Runtime and verifier receive public key and deployment audience only.
    'admin_action_secret_key' => env('WATER_ADMIN_ACTION_SECRET_KEY'),
    'admin_action_public_key' => env('WATER_ADMIN_ACTION_PUBLIC_KEY'),
    'admin_action_audience' => env('WATER_ADMIN_ACTION_AUDIENCE'),
    'admin_action_runtime_origin' => env('WATER_ADMIN_ACTION_RUNTIME_ORIGIN'),
    'admin_action_bank_origin' => env('WATER_ADMIN_ACTION_BANK_ORIGIN'),
    'admin_action_review_origin' => env('WATER_ADMIN_ACTION_REVIEW_ORIGIN'),
    'subscriber_transfers' => env('WATER_CANDIDATE_SUBSCRIBER_TRANSFERS', false),
    'treasury_opening_funding' => env('WATER_CANDIDATE_TREASURY_OPENING_FUNDING', false),
    'treasury_transfers' => env('WATER_CANDIDATE_TREASURY_TRANSFERS', false),
    'refunds' => env('WATER_CANDIDATE_REFUNDS', false),
    'cash_count_adjustments' => env('WATER_CANDIDATE_CASH_COUNT_ADJUSTMENTS', false),
    'bank_evidence' => env('WATER_CANDIDATE_BANK_EVIDENCE', false),
    'bank_fees' => env('WATER_CANDIDATE_BANK_FEES', false),
    'cash_handovers' => env('WATER_CANDIDATE_CASH_HANDOVERS', false),
    'late_cash_settlements' => env('WATER_CANDIDATE_LATE_CASH_SETTLEMENTS', false),
    'noncash_settlements' => env('WATER_CANDIDATE_NONCASH_SETTLEMENTS', false),
    'collection_evidence' => env('WATER_CANDIDATE_COLLECTION_EVIDENCE', false),
    'cash_session_lifecycle' => env('WATER_CANDIDATE_CASH_SESSION_LIFECYCLE', false),
    'cash_receipts' => env('WATER_CANDIDATE_CASH_RECEIPTS', false),
    'void_api' => env('WATER_CANDIDATE_VOID_API', false),
];
