<?php

namespace App\Modules\Studies;

use App\Modules\Finance\Planning\MonthlyPlanWriter;
use App\Modules\Finance\Planning\PlanItemWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Puts the price of a course in the plan of a month (decision 10): one planned expense tied to
 * the course. Paying it is linked like any planned item, so planned and paid never add up twice.
 */
class CoursePlanner
{
    public function __construct(private readonly MonthlyPlanWriter $plans, private readonly PlanItemWriter $items) {}

    /** @return array{0: array<string, mixed>, 1: bool} the item and whether it was created now */
    public function plan(string $userId, string $courseId, array $input): array
    {
        $data = Fields::check($input, [
            'month' => fn (mixed $v): ?string => is_string($v) && preg_match('/^(19|2[01])\d\d-(0[1-9]|1[0-2])-01$/D', $v) === 1 ? null : 'date',
            'item_id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v, 7) ? null : 'uuid',
        ]);
        $course = Str::isUuid($courseId) ? DB::table('courses')->where('user_id', $userId)->where('id', strtolower($courseId))->whereNull('deleted_at')->first() : null;
        $course ?? throw new ProblemException('not_found', 404);

        if (! $course->price_cents) {
            throw new ProblemException('course_without_price', 422);
        }

        $itemId = strtolower($data['item_id']);
        $same = DB::table('monthly_plan_items')->where('user_id', $userId)->where('id', $itemId)->first();

        if ($same !== null) {
            return $same->course_id === $course->id && $same->deleted_at === null
                ? [$this->items->toArray($same), false] : throw new ProblemException('write_rejected', 409);
        }

        $planId = MonthlyPlanWriter::id($userId, $data['month'], $course->currency);

        if (! DB::table('monthly_plans')->where('user_id', $userId)->where('id', $planId)->whereNull('deleted_at')->exists()) {
            $this->plans->put($userId, $planId, null, true, ['month' => $data['month'], 'currency' => $course->currency, 'opening_available_cents' => null, 'note' => null]);
        }

        [$row] = $this->items->create($userId, [
            'id' => $itemId, 'plan_id' => $planId, 'kind' => 'expense', 'description' => mb_substr($course->name, 0, 200),
            'amount_cents' => (int) $course->price_cents, 'category_id' => null, 'investment_product_id' => null, 'sort_order' => 0,
            'course_id' => $course->id,
        ]);

        return [is_array($row) ? $row : $this->items->toArray($row), true];
    }
}
