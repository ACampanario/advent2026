<?php
/**
 * Message form. chat.js sends it to the streaming endpoint (Part II); without JS it is a plain
 * POST to the Part I endpoint.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Conversation|null $conversation
 */
?>
<?= $this->Form->create(null, [
    'url' => ['controller' => 'Conversations', 'action' => 'message'],
    'class' => 'chat-composer',
    'data-chat-form' => 'true',
    'data-stream-url' => $this->Url->build(['controller' => 'Conversations', 'action' => 'stream']),
    'data-conversations-url' => $this->Url->build(['controller' => 'Conversations', 'action' => 'index']),
]) ?>
<?= $this->Form->hidden('conversation_id', ['value' => $conversation?->id]) ?>
<div class="input-group">
    <?= $this->Form->textarea('message', [
        'class' => 'form-control',
        'rows' => 2,
        'maxlength' => \App\Controller\ConversationsController::MAX_MESSAGE_LENGTH,
        'placeholder' => __('Ask the shop assistant…'),
        'required' => true,
        'label' => false,
        'data-chat-input' => 'true',
    ]) ?>
    <button type="submit" class="btn btn-primary" data-chat-submit="true" data-busy-text="<?= h(__('Thinking…')) ?>"
            data-send-text="<?= h(__('Send')) ?>" data-stop-text="<?= h(__('Stop')) ?>">
        <?= __('Send') ?>
    </button>
</div>
<?= $this->Form->end() ?>
