<?php
// =====================================================
// src/Events/StudentEnrolled.php
// =====================================================
namespace Ruya\Events;

final class StudentEnrolled
{
    public const NAME = 'course.enrolled';

    public function __construct(
        public readonly int    $studentId,
        public readonly int    $courseId,
        public readonly string $courseTitle,
        public readonly string $paymentStatus = 'free',
    ) {}

    public function toArray(): array
    {
        return [
            'student_id'     => $this->studentId,
            'course_id'      => $this->courseId,
            'course_title'   => $this->courseTitle,
            'payment_status' => $this->paymentStatus,
        ];
    }
}
