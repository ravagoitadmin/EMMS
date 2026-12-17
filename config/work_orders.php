<?php

/*
|--------------------------------------------------------------------------
| Work order form codes
|--------------------------------------------------------------------------
|
| The lists printed on the company's paper work order form (Doc ID MINT-WO-NCrn), shared by the create form, the
| completion form and the printed form.
|
*/

return [

    'work_types' => [
        '1' => 'Mechanical',
        '2' => 'Electrical',
        '3' => 'Welding (hot work permit needed)',
        '4' => 'Battery',
        '5' => 'Lubrication',
        '6' => 'Painting',
        '7' => 'Tire',
        '8' => 'Washing',
        '9' => 'Others',
    ],

    'critical_types' => [
        'A1' => 'A1 - Failure causes a catastrophe, and the equipment is critical with few back-ups',
        'A2' => 'A2 - Failure causes a catastrophe',
    ],

    /** The most failure codes one work order can have (the form has room for four). */
    'max_failure_codes' => 4,

    /**
     * What each maintenance department may choose, by department code (departments.dep_code). A department that is
     * not listed here (or has no record yet) sees every code. default_work_type is chosen for a new work order. The lists are the department's own work only.
     */
    'departments' => [
        'MECH' => [
            'default_work_type' => '1',
            'work_types' => ['1', '3'],
            'failure_codes' => ['ARLK', 'ALRM', 'BRNG', 'CALB', 'DIRT', 'ADJS', 'XLUB', 'NOIS', 'VIBR', 'LLUB', 'ALIN', 'NAIR', 'OLLK', 'XHOT', 'BROK', 'OTHERS'],
        ],
        'ELEC' => [
            'default_work_type' => '2',
            'work_types' => ['2', '3'],
            'failure_codes' => ['ALRM', 'CALB', 'DIRT', 'ADJS', 'NOIS', 'VIBR', 'WIRE', 'NPWR', 'XHOT', 'BROK', 'SHRT', 'OTHERS'],
        ],
        'PREV' => [
            'work_types' => ['4', '5', '6', '7', '8', '9'],
            'failure_codes' => ['ARLK', 'DIRT', 'ADJS', 'XLUB', 'LLUB', 'OLLK', 'NPWR', 'WIRE', 'XHOT', 'BROK', 'OTHERS'],
        ],
    ],

    'failure_codes' => [
        'ARLK' => 'Air Leak',
        'ALRM' => 'Alarm or Problem Indicator',
        'BRNG' => 'Bearing Problem',
        'CALB' => 'Calibration Problem',
        'DIRT' => 'Dirt or Foreign Matter Problem',
        'ADJS' => 'Equipment Adjustment Required',
        'XLUB' => 'Excessive Lubrication',
        'NOIS' => 'Excessive Noise',
        'VIBR' => 'Excessive Vibration',
        'LLUB' => 'Lack of Lubrication',
        'WIRE' => 'Loose or Broken Connection or Wire',
        'ALIN' => 'Misalignment',
        'NAIR' => 'No Air',
        'NPWR' => 'No Power',
        'OLLK' => 'Oil Leak',
        'XHOT' => 'Overheating or Smoking',
        'BROK' => 'Part of Equipment is Physically Broken',
        'SHRT' => 'Short Circuit',
        'OTHERS' => 'Others',
    ],
];
