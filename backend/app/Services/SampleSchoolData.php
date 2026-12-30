<?php
namespace App\Services;
use App\Models\{DrivingSchool,User};
/** One visibility rule for school details a school has not confirmed.
 * Partner schools manage their own instructors/cars/prices/courses.
 * Listed schools are sourced directory entries only: their sample
 * operational data is visible in demo sessions, never to the public.
 * A visitor's cloned demo school is visible only inside that session. */
class SampleSchoolData {
 public const LABEL='Sample data, not provided by this school';
 public static function isSample(DrivingSchool $school): bool {
  return $school->demo_session_id !== null || !$school->isPartner();
 }
 public static function canView(?User $user, DrivingSchool $school): bool {
  if (!self::isSample($school)) return true;
  if (!$user || !($user->is_demo ?? false)) return false;
  if ($school->demo_session_id !== null) return (int)$user->demo_session_id === (int)$school->demo_session_id;
  return true;
 }
 public static function label(?User $user, DrivingSchool $school): ?string {
  return self::isSample($school) && self::canView($user,$school) ? __(self::LABEL) : null;
 }
 public static function payload(?User $user, DrivingSchool $school): array {
  $visible=self::canView($user,$school);
  return ['sample_data'=>self::isSample($school),
   'sample_data_label'=>self::label($user,$school),
   'sample_data_visible'=>$visible];
 }
 /** SQL fragment helper for lesson queries: confirmed partner lessons,
  * plus sample lessons only for a demo viewer (own clone only). */
 public static function lessonVisibility($query, ?User $user) {
  return $query->whereHas('vehicle.school', function($s) use($user){
   $s->where('status','Approved')->where(function($q) use($user){
    // Partner: real non-demo Owner/Manager membership.
    $q->where(fn($p)=>$p->whereNull('demo_session_id')->whereHas('partnerMemberships'));
    if ($user && ($user->is_demo ?? false)) {
     $q->orWhere(fn($d)=>$d->whereNull('demo_session_id')->whereDoesntHave('partnerMemberships'));
     if ($user->demo_session_id) $q->orWhere('demo_session_id',$user->demo_session_id);
    }
   });
  });
 }
}
