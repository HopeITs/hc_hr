<?php

/*
 * Reading a national ID card from a scan (ReadsScannedDocuments,
 * <x-document-reader>). What is read only fills the form.
 */

return [
    'reader' => [
        'files' => 'Scanned files',
        'read' => 'Read the card',
        'uploading' => 'Uploading…',
        'drop' => 'Drop the photos of the card here',
        'choose' => 'or choose them from this device',
        'limits' => 'Front and back · JPEG, PNG or PDF · up to :max files, 10 MB each',
        'attached' => 'Attached files',
        'remove' => 'Remove :file',
        'add-first' => 'Attach the card first.',
        'reading' => 'Reading the card… this can take up to a minute.',
        'not-ready' => 'The card reader is not switched on yet. Enter the details by hand for now, and tell the IT team.',
        'daily-limit' => 'The card reader has reached today\'s limit. Enter the details by hand, or try again tomorrow.',
        'document' => 'the document',
        'id-title' => 'Fill from an ID card',
        'id-hint' => 'Attach the front and back of the ID card and the details are typed for you. Only empty fields are filled.',
        'filled' => '{0} Nothing new was read from :doc.|{1} One field was filled from :doc.|[2,*] :count fields were filled from :doc.',
        'check-before-saving' => 'Check every filled field against the paper before saving, the numbers above all.',
        'lite' => 'Read by the lighter model: check the digits',
        'too-many' => 'Too many files read in the last hour. Try again in :minutes minutes.',
    ],
];
