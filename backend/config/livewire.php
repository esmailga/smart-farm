<?php

/** Only what differs from Livewire's defaults. */
return [

    /*
    | Files picked in the panels land in a temporary folder before the form is saved.
    | Only pictures are accepted there, and the number a person can send is limited
    | (more than the 35 images an hour that can be saved, so a wrong pick can be redone).
    */
    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        'rules' => ['required', 'file', 'max:10240', 'mimetypes:image/jpeg,image/png,image/webp'],
        'directory' => null,
        'middleware' => 'throttle:70,60,panel-uploads',
        'preview_mimes' => ['png', 'jpg', 'jpeg', 'webp'],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

];
