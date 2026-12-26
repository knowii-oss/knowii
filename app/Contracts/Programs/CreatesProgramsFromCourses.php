<?php

namespace App\Contracts\Programs;

use App\Models\Community;
use App\Models\Program;
use App\Models\User;

interface CreatesProgramsFromCourses
{
    /**
     * Make a draft with a stage for each section of the course and a step for each lesson (#1865).
     */
    public function create(User $user, Community $community, string $courseCuid): Program;
}
