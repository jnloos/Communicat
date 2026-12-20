<?php

namespace Tests\Feature\Study;

use App\Services\Study\StudyRuns;
use Tests\TestCase;

class StudyRunsCategoryTest extends TestCase
{
    public function test_a_category_name_matches_its_config_key_ignoring_case_and_space(): void
    {
        $this->assertTrue(StudyRuns::isCategory('focus seat', 'focus_seat'));
        $this->assertTrue(StudyRuns::isCategory('  Focus Seat ', 'focus_seat'));
        $this->assertFalse(StudyRuns::isCategory('focus profile', 'focus_seat'));
    }

    public function test_the_name_follows_the_config(): void
    {
        config(['study.tags.study' => 'Studie']);

        $this->assertTrue(StudyRuns::isCategory('studie', 'study'));
        $this->assertFalse(StudyRuns::isCategory('study', 'study'));
    }
}
