<?php

/*
|--------------------------------------------------------------------------
| Projektgruppen in der Seitenleiste
|--------------------------------------------------------------------------
*/

return [
    'empty' => 'Keine Projekte',

    'loading' => 'Wird geladen …',

    'file' => [
        'heading' => 'In Gruppe ablegen',
        'none' => 'Noch keine Gruppe.',
    ],

    'ungrouped' => 'Unsortierte Chats',

    'pager' => [
        'label' => 'Seiten von :list',
        'previous' => 'Vorherige Seite',
        'next' => 'Nächste Seite',
        'position' => 'Seite :page von :pages',
    ],

    'menus' => [
        'project' => 'Projektmenü',
        'group' => 'Gruppenmenü',
    ],

    'actions' => [
        'file' => 'In Gruppe ablegen …',
        'create_group' => 'Gruppe erstellen',
        'rename' => 'Umbenennen',
        'delete_project' => 'Projekt löschen',
        'delete_group' => 'Gruppe löschen',
    ],

    'fields' => [
        'name' => 'Name der Gruppe',
    ],

    'create' => [
        'heading' => 'Neue Gruppe',
        'subheading' => 'Die Gruppe wird angelegt und das Projekt sofort hineingelegt.',
        'submit' => 'Anlegen',
    ],

    'rename_group' => [
        'heading' => 'Gruppe umbenennen',
    ],

    'rename_project' => [
        'heading' => 'Projekt umbenennen',
    ],

    'confirm' => [
        'delete_project' => [
            'title' => 'Projekt löschen?',
            'action' => 'Projekt löschen',
            'message' => 'Das Projekt „:name“ wird mit allen Beiträgen sowie seinen Job- und Prompt-Logs gelöscht. Das lässt sich nicht rückgängig machen.',
        ],
        'delete_group' => [
            'title' => 'Gruppe löschen?',
            'message' => 'Die Projekte bleiben erhalten und rücken zurück in die ungruppierte Liste.',
        ],
    ],
];
