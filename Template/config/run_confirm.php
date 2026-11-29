<div class="page-header">
    <h2><?= t('Run scheduler now') ?></h2>
</div>

<div class="confirm">
    <p><?= t('Run the scheduler now? Due dates for eligible overdue tasks in projects with auto-rescheduling enabled may change.') ?></p>
    <form method="post" action="<?= $this->url->href('SchedulerController', 'run', ['plugin' => 'SchedulerPlugin']) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="confirmed" value="1">
        <?= $this->modal->submitButtons(['submitLabel' => t('Run now'), 'color' => 'red']) ?>
    </form>
</div>
