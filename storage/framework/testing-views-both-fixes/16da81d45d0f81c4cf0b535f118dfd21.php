<?php $__env->startSection('title', $payload['title']); ?>
<?php $__env->startSection('page-style'); ?>
<link rel="stylesheet" href="<?php echo e(asset('css/public-rankings.css')); ?>?v=<?php echo e(filemtime(public_path('css/public-rankings.css'))); ?>">
<link rel="stylesheet" href="<?php echo e(asset('css/event-position-rankings.css')); ?>?v=<?php echo e(filemtime(public_path('css/event-position-rankings.css'))); ?>">
<?php $__env->stopSection(); ?>
<?php $__env->startSection('content'); ?>
<main class="public-ranking-shell" data-event-position-ranking <?php if(!$preview): ?>data-live-url="<?php echo e(route('event-position-rankings.live', $ranking)); ?>"<?php endif; ?>>
  <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($preview): ?><div class="alert alert-warning">Private preview · Saving or previewing does not publish this list.</div><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
  <div class="card public-ranking-card">
    <header class="public-ranking-hero"><div><span class="public-ranking-hero__eyebrow">Cape Tennis leaderboard</span><h1 class="mb-1"><?php echo e($payload['title']); ?></h1><p class="mb-0 text-white-50">Published finishing positions.</p></div><span class="public-ranking-hero__icon" aria-hidden="true"><i class="ti ti-trophy"></i></span></header>
    <div class="public-ranking-summary position-ranking-summary" aria-label="Ranking summary">
      <div class="public-ranking-stat"><span class="public-ranking-stat__value" data-position-summary="divisions"><?php echo e(count($payload['divisions'])); ?></span><span class="public-ranking-stat__label">Divisions</span></div>
      <div class="public-ranking-stat"><span class="public-ranking-stat__value" data-position-summary="players"><?php echo e(collect($payload['divisions'])->sum(fn ($division) => count($division['rows']))); ?></span><span class="public-ranking-stat__label">Players ranked</span></div>
      <div class="public-ranking-stat"><span class="public-ranking-stat__value" data-position-summary="complete"><?php echo e(collect($payload['divisions'])->where('complete', true)->count()); ?></span><span class="public-ranking-stat__label">Final divisions</span></div>
    </div>
    <div class="public-ranking-tools">
      <div class="public-ranking-division-picker"><label for="position-division-select">View division</label><select id="position-division-select" class="form-select form-select-sm" data-position-division><option value="all">All divisions</option><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php $__currentLoopData = $payload['divisions']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $division): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><option value="<?php echo e($division['id']); ?>"><?php echo e($division['name']); ?></option><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?></select><div class="small text-muted mt-1" data-position-status aria-live="polite"></div></div>
      <label class="public-ranking-filter input-group input-group-sm" for="position-player-search"><span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span><input id="position-player-search" class="form-control" type="search" data-position-search placeholder="Search players" autocomplete="off"></label>
      <div class="public-ranking-print"><button class="btn btn-outline-primary btn-sm" type="button" data-position-print><i class="ti ti-printer me-1" aria-hidden="true"></i>Print rankings</button><div class="small text-muted mt-1">Prints the current division and search.</div></div>
    </div>
    <p class="public-ranking-print-context" data-position-print-context></p>
    <div data-position-divisions>
    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php $__currentLoopData = $payload['divisions']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $division): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
      <section class="public-ranking-category" data-position-category="<?php echo e($division['id']); ?>">
        <h2 class="public-ranking-category__heading"><?php echo e($division['name']); ?></h2>
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(!$division['complete']): ?><p class="px-4 pb-3">Results under review</p>
        <?php elseif(!$division['rows']): ?><p class="px-4 pb-3">No ranked players available.</p>
        <?php else: ?><div class="public-ranking-table-wrap"><table class="table public-ranking-table position-ranking-table"><thead><tr><th scope="col">Rank</th><th scope="col">Player</th></tr></thead><tbody>
          <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php $__currentLoopData = $division['rows']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $row): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><tr class="public-ranking-row" data-position-name="<?php echo e(mb_strtolower($row['name'])); ?>"><td class="public-ranking-rank">#<?php echo e($row['position']); ?></td><td class="public-ranking-player"><div class="position-ranking-identity"><span><?php echo e($row['name']); ?></span><a class="position-draw-action" aria-label="View draw for <?php echo e($row['name']); ?>" href="<?php echo e($division['draw_url']); ?>"><span class="public-ranking-player__action">View draw <i class="ti ti-arrow-up-right" aria-hidden="true"></i></span></a></div></td></tr><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        </tbody></table></div><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
      </section>
    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    </div>
  </div>
</main>
<?php $__env->stopSection(); ?>
<?php $__env->startSection('page-script'); ?>
<script src="<?php echo e(asset('js/event-position-rankings.js')); ?>?v=<?php echo e(filemtime(public_path('js/event-position-rankings.js'))); ?>"></script>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('layouts/layoutMaster', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH D:\wamp64\www\ct\resources\views/frontend/ranking/event-positions.blade.php ENDPATH**/ ?>