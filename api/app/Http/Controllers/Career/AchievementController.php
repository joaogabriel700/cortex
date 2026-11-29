<?php

namespace App\Http\Controllers\Career;

use App\Http\Controllers\OwnListController;
use App\Modules\Career\AchievementWriter;

class AchievementController extends OwnListController
{
    public function __construct(AchievementWriter $writer)
    {
        parent::__construct($writer);
    }

    protected function listing(): array
    {
        return ['achievements', [['happened_on', 'desc']]];
    }
}
