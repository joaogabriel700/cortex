<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// owner() and as_() come from AccountsCategoriesTest.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-10 15:00:00');
});

function courseBody(array $extra = []): array
{
    return $extra + ['id' => (string) Str::uuid7(), 'name' => 'Curso', 'area' => null, 'platform' => null, 'link' => null,
        'price_cents' => 9900, 'currency' => 'BRL', 'priority' => 2, 'stage' => 'wishlist'];
}

function conceptBody(array $extra = []): array
{
    return $extra + ['id' => (string) Str::uuid7(), 'title' => 'RLS', 'note' => 'nota', 'sources' => ['https://example.com'],
        'tags' => ['banco'], 'cards' => [['question' => 'O que é?', 'answer' => 'Regra por linha']], 'level' => 'studying',
        'course_ids' => [], 'related_ids' => []];
}

it('links concepts and spaces the reviews', function () {
    [$user, $browser] = owner($this);
    $course = courseBody();
    $browser->post('/api/v1/courses', $course, as_($user))->assertCreated();
    $other = conceptBody(['title' => 'Índices', 'level' => 'want']);
    $browser->post('/api/v1/concepts', $other, as_($user))->assertCreated()->assertJsonPath('data.review_on', null);

    $body = conceptBody(['course_ids' => [$course['id']], 'related_ids' => [$other['id']]]);
    $browser->post('/api/v1/concepts', $body, as_($user))->assertCreated()->assertJsonPath('data.review_on', '2026-03-11');
    $browser->post('/api/v1/concepts', $body, as_($user))->assertOk();

    // The link is seen from both sides.
    $list = collect($browser->get('/api/v1/concepts')->json('data'))->keyBy('title');
    expect($list['Índices']['related_ids'])->toBe([$body['id']])->and($list['RLS']['course_ids'])->toBe([$course['id']]);
    expect($browser->get('/api/v1/today')->json('data.blocks.study_reviews.data'))->toBe([]);

    $this->travelTo('2026-03-11 15:00:00');
    expect($browser->get('/api/v1/today')->json('data.blocks.study_reviews.data.0.title'))->toBe('RLS');
    $review = fn (bool $remembered) => $browser->post("/api/v1/concepts/{$body['id']}/review", ['remembered' => $remembered], as_($user))->assertOk();
    $review(true)->assertJsonPath('data.review_on', '2026-03-14');
    // A repeat on the same day changes nothing.
    $review(true)->assertJsonPath('data.review_on', '2026-03-14');
    $this->travelTo('2026-03-14 15:00:00');
    $review(true)->assertJsonPath('data.review_on', '2026-03-21');
    $this->travelTo('2026-03-21 15:00:00');
    $etag = $review(false)->assertJsonPath('data.review_on', '2026-03-22')->headers->get('ETag');

    // Removing the links on one side removes them on the other.
    $fields = collect($body)->except('id')->all();
    $browser->put("/api/v1/concepts/{$body['id']}", ['related_ids' => [], 'course_ids' => []] + $fields, as_($user, ['If-Match' => $etag]))->assertOk();
    expect(collect($browser->get('/api/v1/concepts')->json('data'))->pluck('related_ids')->flatten()->all())->toBe([]);
});

it('keeps studies private', function () {
    [$user, $browser] = owner($this);
    $course = courseBody();
    $concept = conceptBody();
    $etag = $browser->post('/api/v1/courses', $course, as_($user))->assertCreated()->headers->get('ETag');
    $browser->post('/api/v1/concepts', $concept, as_($user))->assertCreated();
    $browser->post('/api/v1/courses', courseBody(['link' => 'javascript:alert(1)']), as_($user))->assertUnprocessable();

    [$intruder, $other] = owner($this);
    expect($other->get('/api/v1/courses')->json('data'))->toBe([])->and($other->get('/api/v1/concepts')->json('data'))->toBe([]);
    $other->delete("/api/v1/courses/{$course['id']}", as_($intruder, ['If-Match' => $etag]))->assertNotFound();
    $other->post("/api/v1/concepts/{$concept['id']}/review", ['remembered' => true], as_($intruder))->assertNotFound();
    $other->post('/api/v1/concepts', conceptBody(['course_ids' => [$course['id']]]), as_($intruder))->assertUnprocessable();
    $other->post('/api/v1/concepts', conceptBody(['related_ids' => [$concept['id']]]), as_($intruder))->assertUnprocessable();
    $browser->delete("/api/v1/courses/{$course['id']}", as_($user, ['If-Match' => $etag]))->assertNoContent();
});
