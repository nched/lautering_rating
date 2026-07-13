<?php

declare(strict_types=1);

namespace Drupal\lautering_rating;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Maintains review-derived votes and aggregate results.
 */
final class RatingManager {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Replaces every forwarded vote originating from one review.
   */
  public function syncReview(NodeInterface $review): void {
    if ($review->bundle() !== 'tasting' || $review->isNew()) {
      return;
    }

    $source_id = (int) $review->id();
    $old_targets = $this->getSourceTargets('review', $source_id);
    $new_targets = [];
    $transaction = $this->database->startTransaction();

    try {
      $this->database->delete('lautering_rating_vote')
        ->condition('source_type', 'review')
        ->condition('source_id', $source_id)
        ->execute();

      $value = $this->getReviewValue($review);
      $beer = $this->getReviewedBeer($review);

      if ($review->isPublished() && $value !== NULL && $beer !== NULL) {
        $now = $this->time->getRequestTime();
        $targets = [['beer', (int) $beer->id()]];
        $brewery_id = $this->getBreweryId($beer);
        if ($brewery_id !== NULL) {
          $targets[] = ['brewery', $brewery_id];
        }

        foreach ($targets as [$target_type, $target_id]) {
          $this->database->insert('lautering_rating_vote')
            ->fields([
              'source_type' => 'review',
              'source_id' => $source_id,
              'target_type' => $target_type,
              'target_id' => $target_id,
              'uid' => (int) $review->getOwnerId(),
              'value' => $value,
              'created' => (int) $review->getCreatedTime(),
              'changed' => $now,
            ])
            ->execute();
          $new_targets[] = [$target_type, $target_id];
        }
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }

    $this->refreshTargets(array_merge($old_targets, $new_targets));
    $this->syncFlavours($review);
    $this->syncReviewFlags($review);
  }

  /**
   * Synchronizes all reviews referencing a beer.
   */
  public function syncReviewsForBeer(int $beer_id): void {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'tasting')
      ->condition('field_tastedbeer', $beer_id)
      ->execute();

    foreach (array_chunk(array_values($ids), 50) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $review) {
        if ($review instanceof NodeInterface) {
          $this->syncReview($review);
        }
      }
    }
  }

  /**
   * Removes votes produced by a source and refreshes affected results.
   */
  public function removeSource(string $source_type, int $source_id): void {
    $targets = $this->getSourceTargets($source_type, $source_id);
    $this->database->delete('lautering_rating_vote')
      ->condition('source_type', $source_type)
      ->condition('source_id', $source_id)
      ->execute();
    $this->refreshTargets($targets);
    if ($source_type === 'review') {
      $this->removeFlavours($source_id);
    }
  }

  /**
   * Removes votes and results for a deleted target.
   */
  public function removeTarget(string $target_type, int $target_id): void {
    $this->database->delete('lautering_rating_vote')
      ->condition('target_type', $target_type)
      ->condition('target_id', $target_id)
      ->execute();
    $this->database->delete('lautering_rating_result')
      ->condition('target_type', $target_type)
      ->condition('target_id', $target_id)
      ->execute();
    $this->invalidateTarget($target_type, $target_id);
  }

  /**
   * Removes every derived contribution belonging to a deleted beer.
   */
  public function removeBeer(int $beer_id): void {
    $source_ids = $this->database->select('lautering_rating_vote', 'v')
      ->fields('v', ['source_id'])
      ->condition('source_type', 'review')
      ->condition('target_type', 'beer')
      ->condition('target_id', $beer_id)
      ->distinct()
      ->execute()
      ->fetchCol();

    foreach ($source_ids as $source_id) {
      // Also refreshes/removes the corresponding brewery contribution.
      $this->removeSource('review', (int) $source_id);
    }
    $this->removeTarget('beer', $beer_id);
    $this->database->delete('lautering_flavour_observation')->condition('beer_id', $beer_id)->execute();
    $this->database->delete('lautering_flavour_result')->condition('beer_id', $beer_id)->execute();
  }

  /**
   * Rebuilds all review-derived votes and results from canonical content.
   *
   * @return array{reviews: int, votes: int, results: int}
   *   Rebuild statistics.
   */
  public function rebuild(): array {
    $this->database->truncate('lautering_rating_vote')->execute();
    $this->database->truncate('lautering_rating_result')->execute();
    $this->database->truncate('lautering_flavour_observation')->execute();
    $this->database->truncate('lautering_flavour_result')->execute();
    $this->resetBeerCompatibilityFields();

    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'tasting')
      ->sort('nid')
      ->execute();

    $review_count = 0;
    foreach (array_chunk(array_values($ids), 50) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $review) {
        if ($review instanceof NodeInterface) {
          $this->syncReview($review);
          $review_count++;
        }
      }
      $storage->resetCache($chunk);
    }

    $this->cacheTagsInvalidator->invalidateTags(['lautering_rating:list']);

    return [
      'reviews' => $review_count,
      'votes' => (int) $this->database->select('lautering_rating_vote', 'v')->countQuery()->execute()->fetchField(),
      'results' => (int) $this->database->select('lautering_rating_result', 'r')->countQuery()->execute()->fetchField(),
      'flavour_observations' => (int) $this->database->select('lautering_flavour_observation', 'o')->countQuery()->execute()->fetchField(),
      'flavour_results' => (int) $this->database->select('lautering_flavour_result', 'f')->countQuery()->execute()->fetchField(),
    ];
  }

  /**
   * Returns an aggregate result, including a zero-value default.
   */
  public function getResult(string $target_type, int $target_id): array {
    $result = $this->database->select('lautering_rating_result', 'r')
      ->fields('r', ['vote_count', 'vote_sum', 'vote_average'])
      ->condition('target_type', $target_type)
      ->condition('target_id', $target_id)
      ->execute()
      ->fetchAssoc();

    return [
      'count' => (int) ($result['vote_count'] ?? 0),
      'sum' => (float) ($result['vote_sum'] ?? 0),
      'average' => (float) ($result['vote_average'] ?? 0),
    ];
  }

  /**
   * Creates a cache-aware rating summary render array.
   */
  public function buildSummary(string $target_type, int $target_id): array {
    $result = $this->getResult($target_type, $target_id);
    return [
      '#theme' => 'lautering_rating_summary',
      '#average' => $result['average'],
      '#count' => $result['count'],
      '#sum' => $result['sum'],
      '#cache' => [
        'tags' => [
          'lautering_rating:list',
          "lautering_rating:$target_type:$target_id",
        ],
      ],
    ];
  }

  /** Builds a beer's aggregated flavour profile. */
  public function buildFlavourProfile(int $beer_id): array {
    $rows = $this->database->select('lautering_flavour_result', 'f')
      ->fields('f', ['flavour_tid', 'observation_count', 'intensity_average'])
      ->condition('beer_id', $beer_id)->orderBy('intensity_average', 'DESC')->execute()->fetchAll();
    $tids = array_map(static fn(object $row): int => (int) $row->flavour_tid, $rows);
    $terms = $tids ? $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple($tids) : [];
    $flavours = [];
    $tags = ["lautering_flavour:beer:$beer_id", "node:$beer_id"];
    foreach ($rows as $row) {
      $term = $terms[(int) $row->flavour_tid] ?? NULL;
      if (!$term) continue;
      $average = (float) $row->intensity_average;
      $flavours[] = [
        'name' => $term->label(), 'average' => $average, 'value' => $average,
        'display_value' => number_format($average, 1, '.', ''),
        'count' => (int) $row->observation_count,
        'off_flavour' => $term->hasField('field_is_off_flavour') && (bool) $term->get('field_is_off_flavour')->value,
      ];
      $tags = array_merge($tags, $term->getCacheTags());
    }
    usort($flavours, static fn(array $a, array $b): int => [$a['off_flavour'], -$a['average'], $a['name']] <=> [$b['off_flavour'], -$b['average'], $b['name']]);
    $geometry = \lautering_rating_build_flavour_radar_geometry($flavours);
    if (!$geometry) {
      return ['#theme' => 'lautering_flavour_profile', '#flavours' => $flavours, '#cache' => ['tags' => array_unique($tags)]];
    }
    return [
      '#theme' => 'lautering_flavour_radar',
      '#title' => t('Aggregated flavour profile'),
      '#summary' => t('Average flavour intensity accumulated from published reviews.'),
      '#chart_id' => 'beer-flavour-radar-' . $beer_id,
      '#flavours' => $flavours,
      '#grid_polygons' => $geometry['grid_polygons'],
      '#axes' => $geometry['axes'],
      '#data_points' => $geometry['data_points'],
      '#attached' => ['library' => ['lautering_rating/flavour_chart']],
      '#cache' => ['tags' => array_unique($tags)],
    ];
  }

  /** Replaces flavour observations originating from one review. */
  private function syncFlavours(NodeInterface $review): void {
    $source_id = (int) $review->id();
    $beer_ids = $this->getFlavourBeerIds($source_id);
    $this->database->delete('lautering_flavour_observation')->condition('source_id', $source_id)->execute();
    $beer = $this->getReviewedBeer($review);
    if ($review->isPublished() && $beer && $review->hasField('field_flavour_profile')) {
      $entries = [];
      foreach ($review->get('field_flavour_profile')->referencedEntities() as $paragraph) {
        if ($paragraph->hasField('field_flavour') && !$paragraph->get('field_flavour')->isEmpty() && $paragraph->hasField('field_intensity') && !$paragraph->get('field_intensity')->isEmpty()) {
          $tid = (int) $paragraph->get('field_flavour')->target_id;
          $intensity = (int) $paragraph->get('field_intensity')->value;
          if ($tid && $intensity >= 1 && $intensity <= 10) $entries[$tid] = $intensity;
        }
      }
      foreach ($entries as $tid => $intensity) {
        $this->database->insert('lautering_flavour_observation')->fields([
          'source_id' => $source_id, 'beer_id' => (int) $beer->id(), 'flavour_tid' => $tid,
          'uid' => (int) $review->getOwnerId(), 'intensity' => $intensity,
          'created' => (int) $review->getCreatedTime(), 'changed' => $this->time->getRequestTime(),
        ])->execute();
      }
      if ($entries) $beer_ids[] = (int) $beer->id();
    }
    foreach (array_unique($beer_ids) as $beer_id) $this->refreshBeerFlavours((int) $beer_id);
  }

  private function removeFlavours(int $source_id): void {
    $beer_ids = $this->getFlavourBeerIds($source_id);
    $this->database->delete('lautering_flavour_observation')->condition('source_id', $source_id)->execute();
    foreach ($beer_ids as $beer_id) $this->refreshBeerFlavours($beer_id);
  }

  private function getFlavourBeerIds(int $source_id): array {
    return array_map('intval', $this->database->select('lautering_flavour_observation', 'o')->fields('o', ['beer_id'])->condition('source_id', $source_id)->distinct()->execute()->fetchCol());
  }

  private function refreshBeerFlavours(int $beer_id): void {
    $this->database->delete('lautering_flavour_result')->condition('beer_id', $beer_id)->execute();
    $query = $this->database->select('lautering_flavour_observation', 'o');
    $query->addField('o', 'flavour_tid');
    $query->addExpression('COUNT(*)', 'observation_count');
    $query->addExpression('SUM(intensity)', 'intensity_sum');
    $query->addExpression('AVG(intensity)', 'intensity_average');
    foreach ($query->condition('beer_id', $beer_id)->groupBy('flavour_tid')->execute()->fetchAll() as $row) {
      $this->database->insert('lautering_flavour_result')->fields([
        'beer_id' => $beer_id, 'flavour_tid' => (int) $row->flavour_tid,
        'observation_count' => (int) $row->observation_count, 'intensity_sum' => (int) $row->intensity_sum,
        'intensity_average' => round((float) $row->intensity_average, 2), 'changed' => $this->time->getRequestTime(),
      ])->execute();
    }
    $this->cacheTagsInvalidator->invalidateTags(["lautering_flavour:beer:$beer_id", "node:$beer_id"]);
  }

  /**
   * Refreshes one aggregate result from its vote rows.
   */
  private function refreshTarget(string $target_type, int $target_id): void {
    $query = $this->database->select('lautering_rating_vote', 'v');
    $query->addExpression('COUNT(*)', 'vote_count');
    $query->addExpression('COALESCE(SUM(value), 0)', 'vote_sum');
    $query->addExpression('COALESCE(AVG(value), 0)', 'vote_average');
    $result = $query
      ->condition('target_type', $target_type)
      ->condition('target_id', $target_id)
      ->execute()
      ->fetchAssoc();

    $count = (int) ($result['vote_count'] ?? 0);
    if ($count === 0) {
      $this->database->delete('lautering_rating_result')
        ->condition('target_type', $target_type)
        ->condition('target_id', $target_id)
        ->execute();
    }
    else {
      $this->database->merge('lautering_rating_result')
        ->keys([
          'target_type' => $target_type,
          'target_id' => $target_id,
        ])
        ->fields([
          'vote_count' => $count,
          'vote_sum' => round((float) $result['vote_sum'], 2),
          'vote_average' => round((float) $result['vote_average'], 2),
          'changed' => $this->time->getRequestTime(),
        ])
        ->execute();
    }

    if ($target_type === 'beer') {
      $this->updateBeerCompatibilityFields(
        $target_id,
        $count,
        (float) ($result['vote_sum'] ?? 0),
        (float) ($result['vote_average'] ?? 0),
      );
    }

    $this->invalidateTarget($target_type, $target_id);
  }

  /**
   * Mirrors results into legacy beer fields consumed by existing Views.
   *
   * The custom vote and result tables remain authoritative. These field-table
   * values are denormalized compatibility data and can always be rebuilt.
   */
  private function updateBeerCompatibilityFields(
    int $beer_id,
    int $count,
    float $sum,
    float $average,
  ): void {
    $values = [
      'field_total_count' => ['field_total_count_value', $count],
      'field_total_average' => ['field_total_average_value', round($average, 2)],
      'field_field_total_sum' => ['field_field_total_sum_value', round($sum, 2)],
    ];

    foreach ($values as $field_name => [$column, $value]) {
      $this->database->update('node__' . $field_name)
        ->fields([$column => $value])
        ->condition('entity_id', $beer_id)
        ->condition('deleted', 0)
        ->execute();

      $this->database->update('node_revision__' . $field_name)
        ->fields([$column => $value])
        ->condition('entity_id', $beer_id)
        ->condition('deleted', 0)
        ->execute();
    }

    $this->cacheTagsInvalidator->invalidateTags(["node:$beer_id"]);
    $this->entityTypeManager->getStorage('node')->resetCache([$beer_id]);
  }

  /**
   * Clears every legacy beer aggregate before a full rebuild.
   */
  private function resetBeerCompatibilityFields(): void {
    $values = [
      'field_total_count' => ['field_total_count_value', 0],
      'field_total_average' => ['field_total_average_value', 0],
      'field_field_total_sum' => ['field_field_total_sum_value', 0],
    ];

    foreach ($values as $field_name => [$column, $value]) {
      $this->database->update('node__' . $field_name)
        ->fields([$column => $value])
        ->condition('bundle', 'beers')
        ->condition('deleted', 0)
        ->execute();
      $this->database->update('node_revision__' . $field_name)
        ->fields([$column => $value])
        ->condition('bundle', 'beers')
        ->condition('deleted', 0)
        ->execute();
    }
  }

  /**
   * Refreshes a de-duplicated target list.
   */
  private function refreshTargets(array $targets): void {
    $unique = [];
    foreach ($targets as [$type, $id]) {
      $unique[$type . ':' . $id] = [$type, (int) $id];
    }
    foreach ($unique as [$type, $id]) {
      $this->refreshTarget($type, $id);
    }
  }

  /**
   * Returns targets currently connected to a source.
   */
  private function getSourceTargets(string $source_type, int $source_id): array {
    $rows = $this->database->select('lautering_rating_vote', 'v')
      ->fields('v', ['target_type', 'target_id'])
      ->condition('source_type', $source_type)
      ->condition('source_id', $source_id)
      ->execute()
      ->fetchAll();

    return array_map(
      static fn(object $row): array => [$row->target_type, (int) $row->target_id],
      $rows,
    );
  }

  /**
   * Reads and validates the canonical review score.
   */
  private function getReviewValue(NodeInterface $review): ?float {
    if (!$review->hasField('field_review_overall') || $review->get('field_review_overall')->isEmpty()) {
      return NULL;
    }
    $value = (float) $review->get('field_review_overall')->value;
    return ($value >= 0.0 && $value <= 10.0) ? $value : NULL;
  }

  /**
   * Loads the valid beer referenced by a review.
   */
  private function getReviewedBeer(NodeInterface $review): ?NodeInterface {
    if (!$review->hasField('field_tastedbeer') || $review->get('field_tastedbeer')->isEmpty()) {
      return NULL;
    }
    $beer = $review->get('field_tastedbeer')->entity;
    return ($beer instanceof NodeInterface && $beer->bundle() === 'beers') ? $beer : NULL;
  }

  /**
   * Returns the brewery referenced by a beer, when valid.
   */
  private function getBreweryId(NodeInterface $beer): ?int {
    if (!$beer->hasField('field_brewery') || $beer->get('field_brewery')->isEmpty()) {
      return NULL;
    }
    $brewery = $beer->get('field_brewery')->entity;
    return ($brewery instanceof NodeInterface && $brewery->bundle() === 'brewery')
      ? (int) $brewery->id()
      : NULL;
  }

  /**
   * Keeps tasting activity aligned with the user's beer interaction flags.
   */
  private function syncReviewFlags(NodeInterface $review): void {
    if (!$review->isPublished()) {
      return;
    }

    $beer = $this->getReviewedBeer($review);
    if (!$beer) {
      return;
    }

    $user = $this->loadReviewAuthor($review);
    if (!$user) {
      return;
    }

    /** @var \Drupal\flag\FlagServiceInterface $flag_service */
    $flag_service = \Drupal::service('flag');

    $hadThis = $flag_service->getFlagById('had_this');
    if ($hadThis && !$flag_service->getFlagging($hadThis, $beer, $user)) {
      $flag_service->flag($hadThis, $beer, $user);
    }

    $wantToTry = $flag_service->getFlagById('want_to_try');
    if ($wantToTry && $flag_service->getFlagging($wantToTry, $beer, $user)) {
      $flag_service->unflag($wantToTry, $beer, $user);
    }
  }

  /**
   * Loads the author of a tasting node when it is a real user.
   */
  private function loadReviewAuthor(NodeInterface $review): ?UserInterface {
    $uid = (int) $review->getOwnerId();
    if ($uid <= 0) {
      return NULL;
    }

    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * Invalidates cached output for one aggregate target.
   */
  private function invalidateTarget(string $target_type, int $target_id): void {
    $this->cacheTagsInvalidator->invalidateTags([
      'lautering_rating:list',
      "lautering_rating:$target_type:$target_id",
    ]);
  }

}
