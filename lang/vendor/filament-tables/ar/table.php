<?php

/* Only what Filament has no Arabic text for. The rest comes from the package. */
return [
    'column_manager' => [
        'position' => 'الترتيب :position من :count.',
        'position_in_group' => 'الترتيب :position من :count في :group.',
        'reordered' => 'نُقل :column إلى الترتيب :position من :count.',
        'reordered_deferred' => 'نُقل :column إلى الترتيب :position من :count. طبّق الأعمدة لحفظ التغيير.',
        'reordered_in_group' => 'نُقل :column إلى الترتيب :position من :count في :group.',
        'reordered_in_group_deferred' => 'نُقل :column إلى الترتيب :position من :count في :group. طبّق الأعمدة لحفظ التغيير.',
        'actions' => [
            'move_up' => ['label' => 'تحريك :column إلى الأعلى'],
            'move_down' => ['label' => 'تحريك :column إلى الأسفل'],
        ],
    ],
    'columns' => [
        'editable' => [
            'saving' => 'جارٍ حفظ التغيير...',
            'saved' => 'حُفظ التغيير.',
            'failure' => 'لم يتأكد حفظ التغيير. حدّث الصفحة قبل المحاولة مرة أخرى.',
            'unavailable' => 'لم يعد تعديل هذا العنصر ممكناً.',
        ],
    ],
    'actions' => [
        'move_record_up' => ['label' => 'تحريك :label إلى الأعلى'],
        'move_record_down' => ['label' => 'تحريك :label إلى الأسفل'],
    ],
    'reordering' => [
        'position' => ':label، الترتيب :position من :count.',
        'moved' => 'نُقل :label إلى الترتيب :position من :count.',
    ],
];
