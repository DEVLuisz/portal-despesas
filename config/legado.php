<?php

/**
 * Parâmetros da migração do HumHub ("ravanet") para o portal.
 * Os IDs são do banco antigo (tabela user / space).
 */
return [

    'uploads_path' => env('LEGACY_UPLOADS_PATH', 'C:/humhub/uploads/file'),

    // Fotos de perfil (<guid>.jpg já recortada; <guid>_org.jpg é a original, não usada)
    'fotos_path' => env('LEGACY_FOTOS_PATH', 'C:/humhub/uploads/profile_image'),

    // Perfil por usuário do HumHub. Quem não está aqui vira "solicitante".
    // matriz e financeiro veem todas as unidades; admin vê tudo e mantém cadastros.
    'perfis' => [
        1 => 'admin',
        // 10 => 'matriz',
    ],

    // Spaces → unidade + tipo de solicitação. Spaces fora desta lista não são importados.
    'spaces' => [
        8 => ['unidade' => 'Ipiranga', 'tipo' => 'despesa'],
        9 => ['unidade' => 'TI Despesas', 'tipo' => 'despesa'], // despesas internas do setor de TI
        12 => ['unidade' => 'Dragão', 'tipo' => 'despesa'],
        13 => ['unidade' => 'Carretão II', 'tipo' => 'despesa'],
        15 => ['unidade' => 'TI Compras', 'tipo' => 'compra'],  // compras e boletos do TI para as unidades
        16 => ['unidade' => 'Costa Brava', 'tipo' => 'despesa'],
        17 => ['unidade' => 'Ravanello', 'tipo' => 'despesa'],
        18 => ['unidade' => 'Matriz', 'tipo' => 'compra'],
        19 => ['unidade' => 'CERES', 'tipo' => 'despesa'],
    ],

    // Unidades do mesmo grupo se enxergam (quem é de uma vê e abre solicitações na outra).
    // Só vale ao criar a unidade; depois quem manda é o banco.
    'grupos' => [
        'TI Despesas' => 'TI',
        'TI Compras' => 'TI',
    ],

    // Status da tarefa no HumHub → status da solicitação
    'status' => [
        1 => 'aberta',       // pending
        2 => 'em_andamento', // in progress
        3 => 'em_revisao',   // pending review
        4 => 'em_andamento', // (não usado)
        5 => 'concluida',    // completed
    ],

    // task_user.user_type → papel
    'papeis' => [
        0 => 'atribuido',
        1 => 'responsavel',
    ],
];
