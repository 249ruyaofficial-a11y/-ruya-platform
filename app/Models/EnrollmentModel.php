<?php
class EnrollmentModel extends BaseModel {
    protected string $table    = 'enrollments';
    protected string $pk       = 'enrollment_id';
    protected bool   $tenanted = true;  // enrollments مقيّدة بـ institution
    protected bool   $softDelete = false;
}
