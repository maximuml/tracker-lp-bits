<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserAcceptPms;
use App\Enums\UserAppendPromotion;
use App\Enums\UserClickTopic;
use App\Enums\UserFontsize;
use App\Enums\UserTimeType;
use App\Enums\UserTooltip;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Config;

/**
 * @property int $user_id
 * @property int $stylesheet
 * @property string $theme
 * @property string $torrents_view
 * @property int $caticon
 * @property string $fontsize
 * @property int $torrentsperpage
 * @property int $topicsperpage
 * @property int $postsperpage
 * @property string $clicktopic
 * @property string $tooltip
 * @property string $timetype
 * @property string $appendpromotion
 * @property int $appendnew
 * @property int $appendpicked
 * @property int $appendsticky
 * @property int $avatars
 * @property int $bmicon
 * @property int $commentpm
 * @property int $deletepms
 * @property int $dlicon
 * @property int $forumpost
 * @property int $savepms
 * @property int $showclienterror
 * @property int $showcomment
 * @property int $showcomnum
 * @property int $showdescription
 * @property int $showimdb
 * @property int $showlastcom
 * @property int $showlastpost
 * @property int $shownfo
 * @property int $showsmalldescr
 * @property int $signatures
 * @property string $acceptpms
 * @property string|null $notifs
 * @property int $lang
 * @property int $sbnum
 * @property int $sbrefresh
 * @property int $showdlnotice
 * @property int $clientselect
 * @property string|null $info
 * @property int $support
 * @property string $stafffor
 * @property string $supportfor
 * @property string $supportlang
 * @property string|null $page
 * @property string $signature
 */
class UserPreference extends Model
{
    protected $table = 'user_preferences';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    public $timestamps = false;

    /** @var array<string, string> */
    protected $casts = [
        'fontsize' => UserFontsize::class,
        'clicktopic' => UserClickTopic::class,
        'tooltip' => UserTooltip::class,
        'timetype' => UserTimeType::class,
        'appendpromotion' => UserAppendPromotion::class,
        'acceptpms' => UserAcceptPms::class,
    ];

    /** @var list<string> */
    protected $fillable = [
        'user_id', 'stylesheet', 'theme', 'torrents_view', 'caticon', 'fontsize', 'torrentsperpage',
        'topicsperpage', 'postsperpage', 'clicktopic', 'tooltip', 'timetype',
        'appendpromotion', 'appendnew', 'appendpicked', 'appendsticky', 'avatars',
        'bmicon', 'commentpm', 'deletepms', 'dlicon', 'forumpost', 'savepms',
        'showclienterror', 'showcomment', 'showcomnum', 'showdescription',
        'showimdb', 'showlastcom', 'showlastpost', 'shownfo', 'showsmalldescr',
        'signatures', 'acceptpms', 'notifs', 'lang', 'sbnum', 'sbrefresh',
        'showdlnotice', 'clientselect', 'info', 'support', 'stafffor',
        'supportfor', 'supportlang', 'page', 'signature',
    ];

    public function getConnectionName(): string
    {
        /** @var string $name */
        $name = Config::get('nexus.database.default', null);

        return $name;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
