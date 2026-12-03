<?php

// Folder sharing, the Google Drive way (App\Services\Folders\FolderAccess).
return [
    'roles' => [
        'viewer' => 'Viewer',
        'editor' => 'Editor',
        'owner' => 'Owner',
    ],
    'roles-help' => 'Viewer: opens and downloads. Editor: also uploads, makes subfolders, renames and shares. Only the owner deletes.',

    'share' => [
        'groups-title' => 'Share with a group',
        'groups-hint' => 'Everyone in the group has access now, and so will whoever joins it later. Whoever leaves it loses access.',
        'group-type' => 'Group type',
        'group-value' => 'Group',
        'role' => 'Role',
        'add-group' => 'Add group',
        'remove-group' => 'Remove :group',
        'pick-group' => 'Choose a group first.',
        'no-groups' => 'Not shared with any group.',
        'members-now' => '{0} nobody in it now|{1} 1 person in it now|[2,*] :count people in it now',
        'people-title' => 'Share with chosen people',
        'people-hint' => 'Tick the people you want: no group needed. The filter only helps you find them, it does not share with the whole group.',
        'people-any' => 'Anyone in the organisation can be chosen, whatever their department or city.',
        'people-in-group' => 'People in :group',
        'through-group' => 'Has access through: :group',
        'role-of' => 'Role of :name',
        'inherits' => 'Whoever can open the folder above it can also open this one.',
    ],

    'shared-root-hint' => 'These folders were shared with you. To share your own files, make a folder in My folders and share it.',

    // Upload messages of the folders page.
    'upload' => [
        'too_many_uploads' => 'Too many uploads. Please wait a moment before trying again.',
        'no_folder' => 'You must select a folder before uploading files.',
    ],

    // Why a file was refused (App\Livewire\Concerns\ValidatesArchiveUploads), after its name.
    'upload-rejected' => [
        'empty_or_too_large' => 'The file is empty or exceeds the 10 MB limit.',
        'type_not_listed' => 'Only JPG, JPEG, PNG, SVG, PDF, DOCX, XLSX, PPTX, and TXT files are allowed.',
        'type_not_allowed' => 'This file type is not allowed.',
        'blocked_extension' => 'The file name contains a blocked executable or macro extension.',
        'unsafe_name' => 'The file name contains unsafe characters.',
        'not_inspected' => 'The file could not be inspected safely.',
        'php_code' => 'The file contains executable PHP code.',
        'invalid_jpeg' => 'The file is not a valid JPEG image.',
        'invalid_png' => 'The file is not a valid PNG image.',
        'dimensions_unknown' => 'The image dimensions could not be verified.',
        'dimensions_too_large' => 'The image dimensions are too large.',
        'svg_empty' => 'The SVG file is empty.',
        'svg_active_content' => 'The SVG contains active or external content.',
        'svg_event_handlers' => 'The SVG contains event handler attributes.',
        'invalid_svg' => 'The file is not a valid SVG image.',
        'invalid_pdf' => 'The file is not a valid PDF document.',
        'invalid_text' => 'The file is not a valid UTF-8 text document.',
        'office_unavailable' => 'Office file validation is not available on this server.',
        'office_not_zip' => 'The Office file is not a valid zipped Office document.',
        'office_too_many_entries' => 'The Office archive contains too many entries.',
        'office_invalid_structure' => 'The Office file structure is invalid.',
        'office_not_inspected' => 'The Office archive could not be inspected safely.',
        'office_expansion' => 'The Office archive exceeds safe expansion limits or is encrypted.',
        'office_unsafe_paths' => 'The Office file contains unsafe archive paths.',
        'office_macros' => 'The Office file contains macros, embedded objects, or unsafe payloads.',
        'office_external' => 'The Office file contains external links or remote content.',
    ],

    // Drop area and dialog buttons of the folders page.
    'drop' => [
        'title' => 'Drop files here to upload',
        'types' => 'JPG, PNG, SVG, PDF, DOCX, XLSX, PPTX and TXT files are supported',
    ],
    'close' => 'Close',
    'remove-filter' => 'Remove filter',
];
