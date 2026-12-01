<div class="row">
    <div class="col-12 d-flex justify-content-center">
        <?= isset($user) ? $user->renderAvatar(140) : (new \Bonfire\Users\User())->renderAvatar(140) ?>
    </div>
    <div class="col-12 mt-4">
        <?php if (!empty($user->avatar)) : ?>
            <p class="small"><button type="button" class="btn btn-link btn-sm p-0" hx-confirm="<?= lang('Users.deleteImageConfirm') ?>" hx-post="<?= url_to('user-avatar-delete', $user->id) ?>" hx-target="#avatar-place"><?= lang('Users.deleteImage') ?></button>
        <?php endif; ?>
        <input type="file" class="form-control btn-upload" name="avatar" accept="image/*" />
    </div>
</div>
