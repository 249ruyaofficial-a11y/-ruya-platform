<?php
// =====================================================
// src/Events/ExamSubmitted.php
// =====================================================
namespace Ruya\Events;

final class ExamSubmitted
{
    public const NAME = 'exam.submitted';

    public function __construct(
        public readonly int    $studentId,
        public readonly int    $quizId,
        public readonly int    $attemptId,
        public readonly float  $percentage,
        public readonly bool   $passed,
    ) {}

    public function toArray(): array
    {
        return [
            'student_id' => $this->studentId,
            'quiz_id'    => $this->quizId,
            'attempt_id' => $this->attemptId,
            'percentage' => $this->percentage,
            'passed'     => $this->passed,
        ];
    }
}
