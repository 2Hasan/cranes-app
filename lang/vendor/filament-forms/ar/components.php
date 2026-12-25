<?php

/* Only what Filament has no Arabic text for. The rest comes from the package. */
return [
    'builder' => [
        'reordering' => [
            'item' => 'قسم',
            'position' => ':label، الترتيب :position من :count',
            'moved' => 'نُقل :label إلى الترتيب :position من :count',
        ],
    ],
    'file_upload' => [
        'placeholder' => 'لا توجد ملفات',
    ],
    'key_value' => [
        'actions' => [
            'move_down' => ['label' => 'تحريك إلى الأسفل'],
            'move_up' => ['label' => 'تحريك إلى الأعلى'],
        ],
        'reordering' => [
            'row' => 'صف',
            'position' => ':label، الترتيب :position من :count',
            'moved' => 'نُقل :label إلى الترتيب :position من :count',
        ],
    ],
    'repeater' => [
        'reordering' => [
            'item' => 'عنصر',
            'position' => ':label، الترتيب :position من :count',
            'moved' => 'نُقل :label إلى الترتيب :position من :count',
        ],
    ],
    'select' => [
        'error_message' => 'تعذّر تحميل الخيارات. حاول مرة أخرى.',
        'required_description' => 'اختر من القائمة.',
    ],
];
