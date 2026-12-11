<li>
    <form class="sch-toggle" method="post" action="<?= $this->url->href('SchedulerController', 'toggleProject', array('plugin' => 'SchedulerPlugin', 'project_id' => $project['id'])) ?>">
        <?= $this->form->csrf() ?>
        <button type="submit">
            <?= $enabled ? t('Disable auto-reschedule') : t('Enable auto-reschedule') ?>
        </button>
    </form>
</li>
