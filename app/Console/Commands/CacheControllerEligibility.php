<?php

namespace App\Console\Commands;

use App\AcademyCompetency;
use App\Helpers\Helper;
use App\Helpers\VATSIMApi2Helper;
use App\Models\ControllerEligibilityCache;
use App\Promotion;
use App\Transfer;
use App\User;
use App\Visit;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CacheControllerEligibility extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'controller:eligibility {cid? : CID of a single user to calculate eligibility for}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update ControllerEligibilityCache';

    /**
     * Create a new command instance.
     *
     */
    public function __construct()
    {
        parent::__construct();
    }

    public function createRecord(int $cid): ControllerEligibilityCache
    {
        $record = new ControllerEligibilityCache();
        $record->cid = $cid;
        $record->has_consolidation_hours = false;
        $record->save();
        return $record;
    }

    /**
     * Parse a cached DATE column at midnight. A plain createFromFormat('Y-m-d') fills in
     * the current time of day, which made same-day comparisons depend on when the
     * hourly run happened.
     */
    private static function parseDate(string $date): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', $date);
    }

    public function updateControllerEligibility(ControllerEligibilityCache $controllerEligibility, User $user, $userTransfers, $userPromotions, $userVisits, $userAcademyCompetencies)
    {
        $in_vatusa_facility = !in_array($user->facility, ["ZAE", "ZZN", "ZZI"]);
        $visits_vatusa_facility = $userVisits->count() > 0;

        if ($user->flag_homecontroller) {
            // Checks for in division only
            if ($controllerEligibility->is_initial_selection !== false || $controllerEligibility->first_selection_date === null) {
                $first_transfer = $userTransfers->filter(function ($transfer) {
                    return !in_array($transfer->to, ['ZAE', 'ZZN', 'ZZI']) && $transfer->status != 2;
                })->sortBy('created_at')->first();
                if ($first_transfer) {
                    $controllerEligibility->first_selection_date = $first_transfer->created_at;
                    $controllerEligibility->is_initial_selection = false;
                } else {
                    $controllerEligibility->is_initial_selection = true;
                }
            }
            $last_promotion = $userPromotions->filter(function ($promotion) {
                return $promotion->from < 5 && $promotion->to < 7;
            })->sortByDesc('created_at')->first();
            if ($last_promotion) {
                $carbonDate = Carbon::createFromFormat('Y-m-d H:i:s', $last_promotion->created_at);
                $controllerEligibility->last_promotion_date = $carbonDate->toDateString();
            }
            $last_transfer = $userTransfers->filter(function ($transfer) {
                return !in_array($transfer->to, ['ZAE', 'ZZN', 'ZZI']) && $transfer->status === 1;
            })->sortByDesc('updated_at')->first();
            if ($last_transfer) {
                // The 90-day transfer rule counts from when the transfer was accepted
                // (updated_at), not from when it was requested (created_at).
                $carbonDate = Carbon::parse($last_transfer->updated_at ?? $last_transfer->created_at);
                $controllerEligibility->last_transfer_date = $carbonDate->toDateString();
            }
            $lastFacilityExit = $userTransfers->filter(function ($transfer) {
                return in_array($transfer->to, ['ZAE', 'ZZN', 'ZZI']) && !in_array($transfer->from, ['ZAE', 'ZZN', 'ZZI']) && $transfer->status === 1;
            })->sortByDesc('created_at')->first();
            if ($lastFacilityExit && $user->facility == 'ZAE') {
                // Leaving a facility for ZAE counts as a competency at the controller's
                // current rating, dated the day they left. Compared by day: the cache
                // only stores a date, so a same-day exit is not newer than it.
                $carbonDate = Carbon::createFromFormat('Y-m-d H:i:s', $lastFacilityExit->created_at)->startOfDay();
                if ($controllerEligibility->competency_date === null
                    || self::parseDate($controllerEligibility->competency_date)->isBefore($carbonDate)) {
                    $controllerEligibility->competency_date = $carbonDate->toDateString();
                    // The current rating, not the last VATUSA promotion: ratings earned
                    // elsewhere (or never recorded in promotions) left controllers
                    // credited below their rating and flagged as needing an RCE.
                    $controllerEligibility->competency_rating = ($user->rating > 5) ? 5 : (($user->rating == 1) ? 2 : $user->rating);
                }
            }
        } else if ($controllerEligibility->is_initial_selection === null) {
            $controllerEligibility->is_initial_selection = false;
        }
        if ($user->rating >= 4 || $user->flag_homecontroller) {
            $last_visit = $userVisits->sortByDesc('created_at')->first();
            if ($last_visit) {
                $carbonDate = Carbon::createFromFormat('Y-m-d H:i:s', $last_visit->created_at)->startOfDay();
                if ($controllerEligibility->last_visit_date === null) {
                    $controllerEligibility->last_visit_date = $carbonDate->toDateString();
                } else {
                    $carbonCateCurrent = self::parseDate($controllerEligibility->last_visit_date);
                    if ($carbonDate->isAfter($carbonCateCurrent)) {
                        $controllerEligibility->last_visit_date = $carbonDate->toDateString();
                    }
                }
            }
            // A competency can't be dated in the future (some rows hold an expiration
            // date instead). A future date blocks every newer pass from replacing it and
            // looks recent to the 180-day check below, so drop it and rebuild.
            if ($controllerEligibility->competency_date !== null
                && self::parseDate($controllerEligibility->competency_date)->isFuture()) {
                $controllerEligibility->competency_rating = null;
                $controllerEligibility->competency_date = null;
            }
            $target_competency_rating = ($user->rating > 5) ? 5 : (($user->rating == 1) ? 2 : $user->rating);
            if ($controllerEligibility->competency_rating < $target_competency_rating) {
                $controllerEligibility->has_consolidation_hours = false;
            }
            // Being on a facility roster counts as competency at the current rating, so
            // keep the date current. Only refreshing when the rating was below target let
            // members who stayed at one rating lapse after 180 days and be flagged as
            // needing an RCE.
            if (($in_vatusa_facility || $visits_vatusa_facility)
                && $controllerEligibility->competency_rating <= $target_competency_rating) {
                $controllerEligibility->competency_rating = $target_competency_rating;
                $carbonDate = Carbon::now();
                $controllerEligibility->competency_date = $carbonDate->toDateString();
            }
            if ($controllerEligibility->competency_date === null
                || self::parseDate($controllerEligibility->competency_date)->diffInDays(Carbon::now()) > 180) {
                $competencies = $userAcademyCompetencies->sortByDesc('completion_timestamp');
                foreach ($competencies as $competency) {
                    $carbonDate = Carbon::createFromFormat('Y-m-d H:i:s', $competency->completion_timestamp)->startOfDay();
                    if ($controllerEligibility->competency_date === null || $carbonDate->isAfter(self::parseDate($controllerEligibility->competency_date))) {
                        $controllerEligibility->competency_rating = $competency->course->rating;
                        $controllerEligibility->competency_date = $carbonDate->toDateString();
                        $controllerEligibility->has_consolidation_hours = false;
                    }
                }
            }
        }
        $controllerEligibility->save();
    }

    private
    function checkControllerHours(ControllerEligibilityCache $controllerEligibility)
    {
        // \App\Jobs\UpdateControllerHoursJob::dispatch($controllerEligibility->cid);

        $user = User::where('cid', $controllerEligibility->cid)->first();
        $in_vatusa_facility = !in_array($user->facility, ["ZAE", "ZZN", "ZZI"]);

        if ($user->rating > 1) {
            if ($controllerEligibility->has_consolidation_hours !== true &&
                (($user->flag_homecontroller && $in_vatusa_facility) || (!$user->flag_homecontroller && $user->rating >= 4))
                && !$controllerEligibility->is_initial_selection) {
                $attempt = 0;
                while ($attempt < 3) {
                    $attempt++;
                    $ratingHours = VATSIMApi2Helper::fetchRatingHours($user->cid);
                    $short = strtolower(Helper::ratingShortFromInt($user->rating));
                    if ($ratingHours) {
                        if ($ratingHours[$short] >= 50) {
                            $controllerEligibility->has_consolidation_hours = true;
                        } else if ($user->rating > 4 && ($ratingHours['c1'] + $ratingHours['c3'] + $ratingHours['i1'] + $ratingHours['i3']) >= 50) {
                            $controllerEligibility->has_consolidation_hours = true;
                        } else if ($user->rating > 4) {
                            $controllerEligibility->has_consolidation_hours = false;
                            $controllerEligibility->consolidation_hours =
                                ($ratingHours['c1'] + $ratingHours['c3'] + $ratingHours['i1'] + $ratingHours['i3']);
                        } else {
                            $controllerEligibility->has_consolidation_hours = false;
                            $controllerEligibility->consolidation_hours = $ratingHours[$short];
                        }
                        break;
                    } else {
                        Log::warning("UpdateControllerHoursJob: Rating hours object returned as empty for {$user->cid}");
                        sleep(60);
                    }
                }
            }
        }
        $controllerEligibility->save();
    }


    /**
     * Execute the console command.
     *
     * @return mixed
     * @throws \Exception
     */
    public
    function handle()
    {
        if ($this->argument('cid')) {
            $cid = $this->argument('cid');
            $user = User::find($cid);
            if (!$user) {
                $this->error("Invalid CID");
                return;
            }

            $rec = ControllerEligibilityCache::where('cid', $cid)->first();
            if (!$rec) {
                $rec = $this->createRecord($cid);
            }

            // Fetch related data for this single user
            $userTransfers = Transfer::where('cid', $cid)->get();
            $userPromotions = Promotion::where('cid', $cid)->get();
            $userVisits = Visit::where('cid', $cid)->get();
            $userAcademyCompetencies = AcademyCompetency::where('cid', $cid)->with('course')->get();

            $this->updateControllerEligibility($rec, $user, $userTransfers, $userPromotions, $userVisits, $userAcademyCompetencies);
            $this->checkControllerHours($rec);
            return;
        }

        $cids_to_check = DB::select("select c.cid
                                            from controllers c
                                                     left join controller_eligibility_cache ec on c.cid = ec.cid
                                            where c.rating > 0
                                              AND (c.flag_homecontroller OR c.rating > 3)
                                              AND ec.cid is null
                                              AND c.facility != 'ZZI'");
        $total = count($cids_to_check);
        $i = 0;
        foreach ($cids_to_check as $cid) {
            $i++;
            Log::info("[{$i}/{$total}] Creating record for {$cid->cid}");
            $this->createRecord($cid->cid);
        }
        $page = 0;
        $recordsPerPage = 250;
        while (true) {
            Log::info("Loading page {$page}");
            // General Eligibility checks
            $records = ControllerEligibilityCache::offset($page * $recordsPerPage)->limit($recordsPerPage)->get();
            if (count($records) == 0) {
                break;
            }
            $cidsForProcessing = $records->pluck('cid')->toArray();

            // Batch fetch all related data for the CIDs
            $users = User::whereIn('cid', $cidsForProcessing)->get()->keyBy('cid');
            $transfersByCid = Transfer::whereIn('cid', $cidsForProcessing)->get()->groupBy('cid');
            $promotionsByCid = Promotion::whereIn('cid', $cidsForProcessing)->get()->groupBy('cid');
            $visitsByCid = Visit::whereIn('cid', $cidsForProcessing)->get()->groupBy('cid');
            $academyCompetenciesByCid = AcademyCompetency::whereIn('cid', $cidsForProcessing)->with('course')->get()->groupBy('cid');


            $total = count($records);
            $i = 0;
            foreach ($records as $record) {
                $i++;
                Log::info("[{$i}/{$total}] Updating eligibility for {$record->cid}");
                $user = $users->get($record->cid);

                if ($user) {
                    $userTransfers = $transfersByCid->get($record->cid, collect());
                    $userPromotions = $promotionsByCid->get($record->cid, collect());
                    $userVisits = $visitsByCid->get($record->cid, collect());
                    $userAcademyCompetencies = $academyCompetenciesByCid->get($record->cid, collect());
                    $this->updateControllerEligibility($record, $user, $userTransfers, $userPromotions, $userVisits, $userAcademyCompetencies);
                } else {
                    Log::warning("CacheControllerEligibility: User {$record->cid} not found for eligibility update, skipping.");
                }
            }
            $page++;
        }

        // Hours checks
        $records = ControllerEligibilityCache::where(function ($q) {
                $q->where('has_consolidation_hours', false)
                    ->orWhereNull('has_consolidation_hours');
            })
            ->where('is_initial_selection', false)
            ->where('competency_rating', '>', 1)
            ->get();
        $total = count($records);
        $i = 0;
        foreach ($records as $record) {
            $i++;
            Log::info("[{$i}/{$total}] Checking hours for {$record->cid}");
            $this->checkControllerHours($record);
        }
    }
}
