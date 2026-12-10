<?php
// =====================================================
// src/Events/CourseCreated.php
// =====================================================
namespace Ruya\Events;

final class CourseCreated
{
    public const NAME = 'course.created';

    public function __construct(
        public readonly int    $courseId,
        public readonly int    $instructorId,
        public readonly string $title,
        public readonly ?int   $institutionId = null,
    ) {}

    public function toArray(): array
    {
        return [
            'course_id'      => $this->courseId,
            'instructor_id'  => $this->instructorId,
            'title'          => $this->title,
            'institution_id' => $this->institutionId,
        ];
    }
}
