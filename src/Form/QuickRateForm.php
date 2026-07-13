<?php

declare(strict_types=1);

namespace Drupal\lautering_rating\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseDialogCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class QuickRateForm extends FormBase {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('entity_type.manager'));
  }

  public function getFormId(): string {
    return 'lautering_rating_quick_rate';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    $beer = $this->requireBeer($node);
    $form_state->set('beer_id', (int) $beer->id());

    $form['#tree'] = TRUE;

    $form['intro'] = [
      '#markup' => $this->t('Give @beer a fast score now. You can always come back later and write a full review.', [
        '@beer' => $beer->label(),
      ]),
    ];

    $form['overall'] = [
      '#type' => 'select',
      '#title' => $this->t('Overall'),
      '#required' => TRUE,
      '#options' => array_combine(range(1, 10), range(1, 10)),
      '#default_value' => 7,
      '#description' => $this->t('1 = no thanks, 10 = pour me another.'),
    ];

    $form['note'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Quick note'),
      '#required' => FALSE,
      '#rows' => 3,
      '#maxlength' => 600,
      '#description' => $this->t('Optional. Keep it short if you want.'),
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save quick rate'),
      '#button_type' => 'primary',
      '#ajax' => [
        'callback' => '::ajaxSubmit',
      ],
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $beer = $this->loadBeerFromState($form_state);
    $overall = (int) $form_state->getValue('overall');
    $note = trim((string) $form_state->getValue('note'));
    $shortText = $note !== ''
      ? $note
      : (string) $this->t('Quick rate: @score/10.', ['@score' => (string) $overall]);

    $node = $this->entityTypeManager->getStorage('node')->create([
      'type' => 'tasting',
      'title' => (string) $this->t('Quick rate: @beer', ['@beer' => $beer->label()]),
      'uid' => $this->currentUser()->id(),
      'field_tastedbeer' => [['target_id' => (int) $beer->id()]],
      'field_review_overall' => $overall,
      'field_tasting' => [
        'value' => $shortText,
        'format' => 'restricted_html',
      ],
      'field_servingtype' => 'bottle',
      'field_needs_review' => 1,
      'field_purity_of_taste' => $overall,
      'field_purity_of_smell' => $overall,
      'field_quality_of_bitterness' => $overall,
      'field_hopearoma' => $overall,
      'field_intensity_of_bitterness' => $this->toFivePointScale($overall),
      'field_mouth_fullness' => $this->toFivePointScale($overall),
      'field_tingle' => $this->toFivePointScale($overall),
    ]);

    $node->setPublished(TRUE);
    $node->save();

    $form_state->set('redirect_url', $beer->toUrl()->toString());
    $form_state->setRedirectUrl($beer->toUrl());
    $this->messenger()->addStatus($this->t('Your quick rate for @beer has been saved.', [
      '@beer' => $beer->label(),
    ]));
  }

  public function ajaxSubmit(array &$form, FormStateInterface $form_state) {
    if ($form_state->hasAnyErrors()) {
      return $form;
    }

    $response = new AjaxResponse();
    $response->addCommand(new CloseDialogCommand());
    $response->addCommand(new RedirectCommand((string) $form_state->get('redirect_url')));
    return $response;
  }

  private function requireBeer(?NodeInterface $node): NodeInterface {
    if (!$node instanceof NodeInterface || $node->bundle() !== 'beers') {
      throw new NotFoundHttpException();
    }

    return $node;
  }

  private function loadBeerFromState(FormStateInterface $form_state): NodeInterface {
    $beer_id = (int) $form_state->get('beer_id');
    $beer = $this->entityTypeManager->getStorage('node')->load($beer_id);
    if (!$beer instanceof NodeInterface || $beer->bundle() !== 'beers') {
      throw new NotFoundHttpException();
    }

    return $beer;
  }

  private function toFivePointScale(int $overall): int {
    return max(1, min(5, (int) round($overall / 2)));
  }

}
