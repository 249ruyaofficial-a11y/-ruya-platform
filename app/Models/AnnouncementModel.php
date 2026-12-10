<?php
class AnnouncementModel extends BaseModel {
    protected string $table    = 'announcements';
    protected string $pk       = 'announcement_id';
    protected bool   $tenanted = true;
    protected bool   $softDelete = true;
}
