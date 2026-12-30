<?php

// Só os valores que diferem do padrão do Livewire 4 (o restante vem do pacote).
// Atenção: a mescla com o padrão é rasa; uma chave definida aqui substitui o bloco inteiro do pacote.
return [
    // O starter kit usa resources/views/components/layouts/app.blade.php
    'component_layout' => 'components.layouts.app',

    // Anexos de até 30 MB (App\Support\Arquivos::MAX_KB). O php.ini precisa aceitar isso (upload_max_filesize/post_max_size).
    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        'rules' => ['required', 'file', 'max:30720'],
        'directory' => null,
        'middleware' => 'throttle:120,1',
        'preview_mimes' => ['png', 'gif', 'jpg', 'jpeg', 'webp'],
        'max_upload_time' => 10,
        'cleanup' => true,
    ],
];
