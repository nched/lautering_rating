<?php

declare(strict_types=1);

namespace Drupal\lautering_rating\Commands;

use Drupal\lautering_rating\RatingManager;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for Lautering Rating.
 */
final class RatingCommands extends DrushCommands {

  public function __construct(
    private readonly RatingManager $ratingManager,
  ) {
    parent::__construct();
  }

  /**
   * Rebuilds votes and aggregate results from review content.
   */
  #[CLI\Command(name: 'lautering:ratings-rebuild', aliases: ['lrr'])]
  public function rebuild(): void {
    $result = $this->ratingManager->rebuild();
    $this->logger()->success(sprintf(
      'Processed %d reviews into %d rating votes, %d rating results, %d flavour observations, and %d flavour results.',
      $result['reviews'],
      $result['votes'],
      $result['results'],
      $result['flavour_observations'],
      $result['flavour_results'],
    ));
  }

}
