<div class="page-header">
    <h2><?= t('Scheduler') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split">
    <form method="post" action="<?= $this->url->href('SchedulerController', 'save', ['plugin' => 'SchedulerPlugin']) ?>" data-settings-form>
        <?= $this->form->csrf() ?>

        <section data-slot="settings-section">
            <header><h3><?= t('Schedule') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-kind="toggle" data-width="xs">
                    <?= $this->form->label(t('Enable the scheduler'), 'master') ?>
                    <p class="form-help" data-part="desc" id="master-desc"><?= t('Allow sweeps to reschedule overdue tasks in projects that have opted in.') ?></p>
                    <div data-part="control">
                        <input type="checkbox" role="switch" data-slot="switch" id="form-master" name="master" value="1"
                               aria-describedby="master-desc"<?= $master ? ' checked' : '' ?>>
                    </div>
                </div>

                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('Daily target hour'), 'target_hour') ?>
                    <p class="form-help" data-part="desc" id="target-hour-desc"><?= t('0 to 23.') ?></p>
                    <div data-part="control">
                        <?= $this->form->number('target_hour', ['target_hour' => $target_hour], [], ['min="0"', 'max="23"', 'aria-describedby="target-hour-desc"']) ?>
                        <p data-part="error" id="target-hour-error" hidden></p>
                    </div>
                </div>

                <div data-slot="setting" data-width="sm">
                    <?= $this->form->label(t('Working days'), 'working_days') ?>
                    <p class="form-help" data-part="desc" id="working-days-desc"><?= t('Enter comma-separated ISO weekday numbers (1 = Monday, 7 = Sunday).') ?></p>
                    <div data-part="control">
                        <?= $this->form->text('working_days', ['working_days' => $working_days], [], ['aria-describedby="working-days-desc"']) ?>
                    </div>
                </div>

                <div data-slot="setting" data-kind="list" data-width="full">
                    <?= $this->form->label(t('Holidays'), 'holidays') ?>
                    <p class="form-help" data-part="desc" id="holidays-desc"><?= t('One YYYY-MM-DD per line.') ?></p>
                    <div data-part="control">
                        <div data-slot="list-editor">
                            <?= $this->form->textarea('holidays', ['holidays' => $holidays], [], ['rows="3"', 'spellcheck="false"', 'aria-describedby="holidays-desc"']) ?>
                        </div>
                    </div>
                </div>

                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('De-clump threshold'), 'declump') ?>
                    <p class="form-help" data-part="desc" id="declump-desc"><?= t('0 turns it off; otherwise the most tasks per day before spreading.') ?></p>
                    <div data-part="control">
                        <?= $this->form->number('declump', ['declump' => $declump], [], ['min="0"', 'aria-describedby="declump-desc"']) ?>
                        <p data-part="error" id="declump-error" hidden></p>
                    </div>
                </div>

                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('Calendar badge window'), 'badge_days') ?>
                    <p class="form-help" data-part="desc" id="badge-days-desc"><?= t('How long to show the auto-moved badge after a task is rescheduled. Set to 0 to hide the badge.') ?></p>
                    <div data-part="control">
                        <span data-part="with-unit">
                            <?= $this->form->number('badge_days', ['badge_days' => $badge_days], [], ['min="0"', 'aria-describedby="badge-days-desc"']) ?>
                            <?= t('days') ?>
                        </span>
                        <p data-part="error" id="badge-days-error" hidden></p>
                    </div>
                </div>
            </div>
        </section>

        <section data-slot="settings-section">
            <header><h3><?= t('Options') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-kind="toggle" data-width="xs">
                    <?= $this->form->label(t('Skip blocked tasks'), 'respect_blocks') ?>
                    <p class="form-help" data-part="desc" id="respect-blocks-desc"><?= t('When DependencyPlugin is installed, leave tasks with open blockers at their current due dates.') ?></p>
                    <div data-part="control">
                        <input type="checkbox" role="switch" data-slot="switch" id="form-respect_blocks" name="respect_blocks" value="1"
                               aria-describedby="respect-blocks-desc"<?= $respect_blocks ? ' checked' : '' ?>>
                    </div>
                </div>

                <div data-slot="setting" data-kind="toggle" data-width="xs">
                    <?= $this->form->label(t('Post to project activity'), 'post_activity') ?>
                    <p class="form-help" data-part="desc" id="post-activity-desc"><?= t('Post a summary to each affected project’s activity stream after a sweep moves tasks.') ?></p>
                    <div data-part="control">
                        <input type="checkbox" role="switch" data-slot="switch" id="form-post_activity" name="post_activity" value="1"
                               aria-describedby="post-activity-desc"<?= $post_activity ? ' checked' : '' ?>>
                    </div>
                </div>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>

    <section data-slot="settings-section" data-tone="danger" data-own-actions>
        <header><h3><?= t('Run now') ?></h3></header>
        <div data-part="body">
            <?php if (! empty($last_run)): ?>
                <p class="text-muted"><?= t('Last automatic run:') ?> <?= $this->text->e($last_run) ?></p>
            <?php endif ?>

            <div data-slot="setting" data-kind="action">
                <div data-part="label"><?= t('Manual sweep') ?></div>
                <p class="form-help" data-part="desc"><?= t('Preview the number of tasks that would move, or run the sweep to update their due dates.') ?></p>
                <div data-part="control">
                    <form method="post" action="<?= $this->url->href('SchedulerController', 'run', ['plugin' => 'SchedulerPlugin', 'dry_run' => '1']) ?>">
                        <?= $this->form->csrf() ?>
                        <button type="submit" class="btn"><?= t('Preview (dry run)') ?></button>
                        <?= $this->url->icon('warning', t('Run now'), 'SchedulerController', 'confirmRun', ['plugin' => 'SchedulerPlugin'], false, 'js-modal-confirm btn btn-red') ?>
                    </form>
                </div>
            </div>
        </div>
    </section>
</div>
