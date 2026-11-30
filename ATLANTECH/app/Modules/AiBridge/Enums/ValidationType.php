<?php

namespace App\Modules\AiBridge\Enums;

/**
 * `payload.validation_type` of a VALIDATION job (CT-13).
 * Inside the AI job message (JSON in Redis), not a column, so not in the status vocabulary (CT-21).
 *
 * @not-stored
 */
enum ValidationType: string
{
    case Override = 'OVERRIDE';
    case YardAdjustment = 'YARD_ADJUSTMENT';
}
