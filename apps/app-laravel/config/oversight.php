<?php

return [
    'timezone' => 'Asia/Bangkok',

    /** Days before a deadline when email is sent. Missed rounds catch up later; overdue sends once. */
    'reminder_days' => [30, 14, 7],

    /** Default reminder emails. Admins can replace these from the oversight mail page. */
    'mail_subject' => 'แจ้งเตือนกำหนดดำเนินการกฎหมาย   เหลือ {days} วัน',
    'mail_link_label' => 'ดูรายละเอียดกำหนด',
    'mail_body' => <<<'TEXT'
เรียนผู้รับผิดชอบ

กฎหมาย {title} ใกล้ถึงกำหนดดำเนินการ

{deadlines}

กรุณาเปิดดูรายละเอียดกำหนดได้ที่ {link}
TEXT,

    'mail_proclamation_subject' => 'แจ้งเตือนต้องออกประกาศตามกฎหมาย   เหลือ {days} วัน',
    'mail_proclamation_link_label' => 'ดูรายละเอียดกำหนด',
    'mail_proclamation_body' => <<<'TEXT'
เรียนผู้รับผิดชอบ

กฎหมาย {title} ใกล้ถึงกำหนดต้องออกประกาศฉบับใหม่

{deadlines}

กรุณาเปิดดูรายละเอียดกำหนดได้ที่ {link}
TEXT,

    'published_status' => 'ประกาศแล้ว',

    /** Statuses that no longer need a deadline reminder or an overdue count. */
    'closed_statuses' => ['ประกาศแล้ว', 'ยกเลิก'],

    'statuses' => [
        ['key' => 'drafting', 'label' => 'อยู่ระหว่างการยกร่าง'],
        ['key' => 'submitted', 'label' => 'เสนอเพื่อพิจารณา'],
        ['key' => 'approved', 'label' => 'อนุมัติแล้ว/รอประกาศ'],
        ['key' => 'published', 'label' => 'ประกาศแล้ว'],
        ['key' => 'cancelled', 'label' => 'ยกเลิก'],
    ],
];
