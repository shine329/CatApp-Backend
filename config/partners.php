<?php

/*
 * Partner onboarding defaults. They move to `system_settings` when that table
 * exists (spec § 5.3: setting `partnerVerification.requiredDocuments`).
 */
return [

    'verification' => [
        // Document types that must be on file (not rejected) to approve without a note.
        'required_documents' => ['gst', 'id_proof', 'bank'],
    ],

    'registration' => [
        'max_documents' => 10,
    ],

];
