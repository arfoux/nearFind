<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One region a profile has been physically detected in. `profiles.region` is
 * the home region; this table lets a warga support needs in a region they are
 * currently visiting without losing their home region.
 */
#[Fillable(['profile_id', 'region'])]
class ProfileVisit extends Model {}
