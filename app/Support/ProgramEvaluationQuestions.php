<?php

namespace App\Support;

/**
 * The question set of the post-program evaluation, version 1, per kind (workshop | course).
 *
 * Source of truth for WHAT is asked: the EMC course-review form (repository AbbasCG/emc-course-reviews, commit 088e2366,
 * StoreReviewRequest + review/show.blade.php): four 1-5 ratings, a difficulty level, two required free-text answers, a recommend
 * yes/no and optional notes. The reviewer's name and e-mail fields are dropped: the participant is already known through the
 * invitation. Only the wording changes with the kind (ورشة / دورة).
 *
 * Question shape (what the public inspect endpoint returns): {key, type: rating|choice|text|boolean, label_ar, required, options?, min?, max?}.
 * The keys are the keys of the original form and of the stored answers.
 */
final class ProgramEvaluationQuestions
{
    public const VERSION = 1;

    public const SOURCE = 'AbbasCG/emc-course-reviews@088e2366 (StoreReviewRequest + review/show.blade.php)';

    public const KINDS = ['workshop', 'course'];

    /** @return array<int, array<string, mixed>> */
    public static function forKind(string $kind): array
    {
        $isWorkshop = $kind === 'workshop';
        $noun       = $isWorkshop ? 'الورشة' : 'الدورة';

        return [
            ['key' => 'overall_rating', 'type' => 'rating', 'label_ar' => "التقييم الكلي لـ{$noun}", 'required' => true, 'min' => 1, 'max' => 5],
            ['key' => 'course_content_rating', 'type' => 'rating', 'label_ar' => "محتوى {$noun}", 'required' => true, 'min' => 1, 'max' => 5],
            ['key' => 'instructor_rating', 'type' => 'rating', 'label_ar' => 'المدرب', 'required' => true, 'min' => 1, 'max' => 5],
            ['key' => 'organization_rating', 'type' => 'rating', 'label_ar' => 'التنظيم والإدارة', 'required' => true, 'min' => 1, 'max' => 5],
            ['key' => 'difficulty_level', 'type' => 'choice', 'label_ar' => 'مستوى الصعوبة', 'required' => true, 'options' => ['سهل', 'متوسط', 'صعب']],
            ['key' => 'what_did_you_like', 'type' => 'text', 'label_ar' => "ما الذي أعجبك في {$noun}؟", 'required' => true, 'max_length' => 2000],
            ['key' => 'what_can_be_improved', 'type' => 'text', 'label_ar' => "ما الذي يمكن تحسينه في {$noun}؟", 'required' => true, 'max_length' => 2000],
            ['key' => 'would_recommend', 'type' => 'boolean', 'label_ar' => "هل توصي بـ{$noun} لغيرك؟", 'required' => true],
            ['key' => 'additional_notes', 'type' => 'text', 'label_ar' => 'ملاحظات إضافية', 'required' => false, 'max_length' => 2000],
        ];
    }
}
