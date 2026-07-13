<?php

declare(strict_types=1);

namespace Drupal\lautering_rating\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseDialogCommand;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class QuickAddBeerForm extends FormBase {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('entity_type.manager'));
  }

  public function getFormId(): string {
    return 'lautering_rating_quick_add_beer';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#tree'] = TRUE;

    $form['intro'] = [
      '#markup' => $this->t('Create the beer first, then return to the review with it already selected.'),
    ];

    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Beer name'),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];

    $form['field_brewery'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Brewery'),
      '#target_type' => 'node',
      '#selection_settings' => [
        'target_bundles' => ['brewery'],
      ],
      '#required' => TRUE,
      '#size' => 60,
    ];

    $form['taxonomy_vocabulary_10'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Beer type'),
      '#target_type' => 'taxonomy_term',
      '#selection_settings' => [
        'target_bundles' => ['vocabulary_10'],
      ],
      '#required' => TRUE,
      '#size' => 60,
    ];

    $form['field_alc'] = [
      '#type' => 'number',
      '#title' => $this->t('Alcohol'),
      '#step' => '0.1',
      '#min' => '0',
      '#max' => '100',
      '#required' => FALSE,
      '#description' => $this->t('Optional, in percent ABV.'),
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create beer'),
      '#button_type' => 'primary',
      '#ajax' => [
        'callback' => '::ajaxSubmit',
      ],
    ];

    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $brewery_input = (string) $form_state->getValue('field_brewery');
    $brewery = EntityAutocomplete::extractEntityFromAutocompleteInput($brewery_input, 'node', ['brewery']);
    if (!$brewery instanceof NodeInterface || $brewery->bundle() !== 'brewery') {
      $form_state->setErrorByName('field_brewery', $this->t('Please choose an existing brewery.'));
    }
    else {
      $form_state->setValue('field_brewery', $brewery);
    }

    $type_input = (string) $form_state->getValue('taxonomy_vocabulary_10');
    $term = EntityAutocomplete::extractEntityFromAutocompleteInput($type_input, 'taxonomy_term', ['vocabulary_10']);
    if (!$term instanceof TermInterface) {
      $form_state->setErrorByName('taxonomy_vocabulary_10', $this->t('Please choose a beer type.'));
    }
    else {
      $form_state->setValue('taxonomy_vocabulary_10', $term);
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $brewery = $form_state->getValue('field_brewery');
    $type = $form_state->getValue('taxonomy_vocabulary_10');

    $node = $this->entityTypeManager->getStorage('node')->create([
      'type' => 'beers',
      'title' => $form_state->getValue('title'),
      'field_brewery' => [['target_id' => (int) $brewery->id()]],
      'taxonomy_vocabulary_10' => [['target_id' => (int) $type->id()]],
    ]);

    $alc = trim((string) $form_state->getValue('field_alc'));
    if ($alc !== '') {
      $node->set('field_alc', (float) $alc);
    }

    $node->setPublished(TRUE);
    $node->save();

    $form_state->set('created_beer', [
      'nid' => (int) $node->id(),
      'label' => $node->label(),
    ]);
  }

  public function ajaxSubmit(array &$form, FormStateInterface $form_state) {
    if ($form_state->hasAnyErrors()) {
      return $form;
    }

    $response = new AjaxResponse();
    $created = (array) $form_state->get('created_beer');
    if ($created === []) {
      return $form;
    }

    $value = sprintf('%s (%d)', $created['label'], $created['nid']);
    $response->addCommand(new InvokeCommand('input[name="field_tastedbeer[0][target_id]"]', 'val', [$value]));
    $response->addCommand(new InvokeCommand('input[name="field_tastedbeer[0][target_id]"]', 'trigger', ['change']));
    $response->addCommand(new CloseDialogCommand());
    return $response;
  }

}
