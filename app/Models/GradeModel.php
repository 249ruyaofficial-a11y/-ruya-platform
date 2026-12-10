<?php
class GradeModel extends BaseModel {
    protected string $table    = 'grades';
    protected string $pk       = 'grade_id';
    protected bool   $tenanted = true;  // grades مقيّدة بـ institution
}
