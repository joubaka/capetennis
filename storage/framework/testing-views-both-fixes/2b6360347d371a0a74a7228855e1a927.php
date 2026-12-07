<?php $__env->startSection('title', 'Event position rankings'); ?>
<?php $__env->startSection('content'); ?>
<main class="container-xxl" style="max-width:960px">
  <h1 class="h3">Event position rankings</h1>
  <p><?php echo e($event->name); ?> · Source event</p>
  <p class="text-muted">The ranking year and title do not change the source event or players’ age groups. Only complete divisions show ranked players. Saving settings keeps the list private.</p>
  <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(session('success')): ?><div class="alert alert-success"><?php echo e(session('success')); ?></div><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
  <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($errors->any()): ?><div class="alert alert-danger" role="alert"><?php echo e($errors->first()); ?></div><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
  <form class="card card-body mb-4" method="POST" action="<?php echo e($ranking ? route('event-position-rankings.update', [$event, $ranking]) : route('event-position-rankings.store', $event)); ?>">
    <?php echo csrf_field(); ?> <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($ranking): ?> <?php echo method_field('PUT'); ?><input type="hidden" name="revision" value="<?php echo e($ranking->revision); ?>"><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    <label class="form-label" for="position-ranking-title">Title</label>
    <input class="form-control mb-3" id="position-ranking-title" name="title" maxlength="160" required value="<?php echo e(old('title', $ranking?->title ?? 'Cavaliers Primary School Rankings '.$defaultYear)); ?>">
    <label class="form-label" for="position-ranking-year">Ranking year</label>
    <input class="form-control mb-3" id="position-ranking-year" name="year" type="number" min="2020" max="2100" required value="<?php echo e(old('year', $ranking?->year ?? $defaultYear)); ?>">
    <fieldset class="mb-3"><legend class="h6">Source divisions (up to six)</legend>
      <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php $__empty_1 = true; $__currentLoopData = $draws; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $draw): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
      <label class="d-flex gap-2 mb-2"><input type="checkbox" class="form-check-input" name="draw_ids[]" value="<?php echo e($draw->id); ?>" <?php if(in_array($draw->id, old('draw_ids', $ranking?->draw_ids ?? []))): echo 'checked'; endif; ?>><span><?php echo e($draw->categoryEvent->category->name); ?> · <?php echo e($draw->drawName); ?><?php echo e($draw->published ? '' : ' · Private draw'); ?></span></label>
      <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?><p>No eligible Cavaliers individual draws in this event.</p><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    </fieldset>
    <button class="btn btn-primary align-self-start" type="submit">Save privately</button>
  </form>
  <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($ranking): ?>
  <div class="card card-body gap-3">
    <strong><?php echo e($ranking->published ? 'Published' : 'Private draft'); ?></strong>
    <div><a class="btn btn-outline-primary" href="<?php echo e(route('event-position-rankings.preview', [$event, $ranking])); ?>">Preview rankings</a>
    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($ranking->published): ?><a class="btn btn-outline-secondary" href="<?php echo e(route('event-position-rankings.show', $ranking)); ?>">Public page</a><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?></div>
    <form method="POST" action="<?php echo e(route('event-position-rankings.publication', [$event, $ranking])); ?>"><?php echo csrf_field(); ?> <?php echo method_field('PUT'); ?>
      <input type="hidden" name="revision" value="<?php echo e($ranking->revision); ?>"><input type="hidden" name="published" value="<?php echo e($ranking->published ? 0 : 1); ?>">
      <button class="btn <?php echo e($ranking->published ? 'btn-outline-danger' : 'btn-success'); ?>" type="submit"><?php echo e($ranking->published ? 'Hide rankings' : 'Publish rankings'); ?></button>
    </form>
  </div>
  <?php else: ?>
  <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php $__currentLoopData = $lists; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $list): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><p><a href="<?php echo e(route('event-position-rankings.edit', [$event, $list])); ?>"><?php echo e($list->title); ?></a> · <?php echo e($list->published ? 'Published' : 'Private'); ?></p><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
  <?php echo e($lists->links()); ?>

  <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
</main>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('layouts/layoutMaster', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH D:\wamp64\www\ct\resources\views/backend/ranking/event-positions.blade.php ENDPATH**/ ?>