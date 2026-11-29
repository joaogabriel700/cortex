<?php

namespace App\Http\Controllers\Career;

use App\Http\Controllers\OwnListController;
use App\Modules\Career\ApplicationWriter;

class ApplicationController extends OwnListController
{
    public function __construct(ApplicationWriter $writer)
    {
        parent::__construct($writer);
    }

    protected function listing(): array
    {
        return ['job_applications', [['updated_at', 'desc']]];
    }
}
