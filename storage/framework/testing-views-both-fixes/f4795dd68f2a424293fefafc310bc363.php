<?php $__env->startSection('title', 'Rankings'); ?>

<?php $__env->startSection('page-style'); ?>
<style>
  .rankings-shell { max-width: 1280px; margin: 0 auto; }
  .rankings-hero {
    align-items: center;
    background: linear-gradient(135deg, #172e45 0%, #0e5360 72%, #14796e 145%);
    border-radius: 1rem;
    color: #fff;
    display: grid;
    gap: 1.5rem;
    grid-template-columns: minmax(0, 1fr) auto;
    overflow: hidden;
    padding: clamp(1.35rem, 3vw, 2.35rem);
    position: relative;
  }
  .rankings-hero::after {
    border: 1px solid rgba(255, 255, 255, .16);
    border-radius: 50%;
    content: '';
    height: 13rem;
    position: absolute;
    right: -4.5rem;
    top: -7rem;
    width: 13rem;
  }
  .rankings-hero__content { max-width: 44rem; position: relative; z-index: 1; }
  .rankings-hero__eyebrow {
    color: rgba(255, 255, 255, .76);
    display: block;
    font-size: .75rem;
    font-weight: 700;
    letter-spacing: .07em;
    margin-bottom: .65rem;
    text-transform: uppercase;
  }
  .rankings-hero p { color: rgba(255, 255, 255, .8); font-size: .95rem; }
  .rankings-hero__icon {
    align-items: center;
    background: rgba(255, 255, 255, .13);
    border: 1px solid rgba(255, 255, 255, .18);
    border-radius: 1rem;
    display: flex;
    flex: 0 0 auto;
    font-size: 2rem;
    height: 5rem;
    justify-content: center;
    position: relative;
    width: 5rem;
    z-index: 1;
  }
  .rankings-section-heading { gap: 1rem; }
  .rankings-count {
    background: rgba(20, 121, 110, .12);
    border-radius: 999px;
    color: #14796e;
    font-size: .75rem;
    font-weight: 700;
    padding: .35rem .65rem;
    white-space: nowrap;
  }
  .ranking-card {
    background: var(--bs-card-bg, #fff);
    border: 1px solid rgba(75, 70, 92, .12);
    border-radius: .9rem;
    box-shadow: 0 .25rem 1.1rem rgba(75, 70, 92, .07);
    color: inherit;
    display: flex;
    flex-direction: column;
    min-height: 12.5rem;
    overflow: hidden;
    padding: 1.35rem;
    position: relative;
    transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
  }
  .ranking-card::before {
    background: linear-gradient(90deg, #172e45, #14796e);
    content: '';
    height: .28rem;
    left: 0;
    position: absolute;
    right: 0;
    top: 0;
  }
  .ranking-card:hover {
    border-color: rgba(20, 121, 110, .42);
    box-shadow: 0 .65rem 1.65rem rgba(47, 43, 61, .12);
    color: inherit;
    transform: translateY(-3px);
  }
  .ranking-card:focus-visible { outline: 3px solid rgba(20, 121, 110, .35); outline-offset: 3px; }
  .ranking-card__top { align-items: center; display: flex; justify-content: space-between; margin-bottom: 1.35rem; }
  .ranking-card__icon {
    align-items: center;
    background: rgba(20, 121, 110, .12);
    border-radius: .7rem;
    color: #14796e;
    display: flex;
    flex: 0 0 2.75rem;
    font-size: 1.2rem;
    height: 2.75rem;
    justify-content: center;
  }
  .ranking-card__year {
    background: #f4f4f7;
    border-radius: 999px;
    color: #6d6979;
    font-size: .75rem;
    font-weight: 700;
    padding: .3rem .6rem;
  }
  .ranking-card__name { color: var(--bs-heading-color); font-size: 1rem; line-height: 1.45; overflow-wrap: anywhere; }
  .ranking-card__action { align-items: center; color: #14796e; display: flex; font-size: .82rem; font-weight: 700; gap: .35rem; margin-top: auto; padding-top: 1.25rem; }
  .ranking-card__action .ti { transition: transform .2s ease; }
  .ranking-card:hover .ranking-card__action .ti { transform: translateX(3px); }
  .rankings-empty {
    background: var(--bs-card-bg, #fff);
    border: 1px dashed rgba(75, 70, 92, .22);
    border-radius: .9rem;
    padding: clamp(2.5rem, 7vw, 4.5rem) 1.25rem;
    text-align: center;
  }
  .rankings-empty__icon {
    align-items: center;
    background: rgba(20, 121, 110, .1);
    border-radius: 50%;
    color: #14796e;
    display: inline-flex;
    font-size: 1.6rem;
    height: 3.75rem;
    justify-content: center;
    margin-bottom: 1rem;
    width: 3.75rem;
  }

  @media (prefers-reduced-motion: reduce) {
    .ranking-card, .ranking-card__action .ti { transition: none; }
  }

  @media (max-width: 575.98px) {
    .rankings-hero { grid-template-columns: 1fr; }
    .rankings-hero h1 { font-size: 1.55rem; }
    .rankings-hero__icon { display: none; }
    .rankings-section-heading { align-items: flex-start !important; flex-direction: column; gap: .45rem; }
    .ranking-card { min-height: 10.75rem; padding: 1.15rem; }
  }
</style>
<?php $__env->stopSection(); ?>

<?php $__env->startSection('content'); ?>
<main class="rankings-shell">
  <section class="rankings-hero mb-4" aria-labelledby="rankings-title">
    <div class="rankings-hero__content">
      <span class="rankings-hero__eyebrow">Cape Tennis leaderboards</span>
      <h1 class="text-white mb-2" id="rankings-title">Published rankings</h1>
      <p class="mb-0">Choose a ranking list to view player positions and results.</p>
    </div>
    <span class="rankings-hero__icon" aria-hidden="true"><i class="ti ti-trophy"></i></span>
  </section>

  <section aria-labelledby="published-series-heading">
    <div class="rankings-section-heading d-flex align-items-center justify-content-between mb-3 px-1">
      <div>
        <h2 class="h5 mb-1" id="published-series-heading">Select a ranking list</h2>
        <p class="text-muted small mb-0">Only currently published leaderboards are listed.</p>
      </div>
      <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($series->isNotEmpty()): ?>
        <span class="rankings-count"><?php echo e($series->count()); ?> <?php echo e(Str::plural('series', $series->count())); ?></span>
      <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    </div>

    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($series->isEmpty() && ($positionRankings ?? collect())->isEmpty()): ?>
      <div class="rankings-empty">
        <span class="rankings-empty__icon" aria-hidden="true"><i class="ti ti-trophy-off"></i></span>
        <h3 class="h5 mb-2">No rankings published yet</h3>
        <p class="text-muted mb-0">Published series leaderboards will appear here when they are ready.</p>
      </div>
    <?php else: ?>
      <div class="row g-3 g-lg-4">
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php $__currentLoopData = $series; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $s): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
          <div class="col-sm-6 col-xl-4">
            <a href="<?php echo e(route('frontend.ranking.show', $s->id)); ?>"
               class="ranking-card text-decoration-none h-100"
               aria-label="View <?php echo e($s->name); ?> rankings">
              <div class="ranking-card__top">
                <span class="ranking-card__icon" aria-hidden="true"><i class="ti ti-list-numbers"></i></span>
                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($s->year && !str_contains($s->name, (string) $s->year)): ?>
                  <span class="ranking-card__year"><?php echo e($s->year); ?></span>
                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
              </div>
              <h3 class="ranking-card__name h6 mb-0"><?php echo e($s->name); ?></h3>
              <span class="ranking-card__action">View leaderboard <i class="ti ti-arrow-right" aria-hidden="true"></i></span>
            </a>
          </div>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php $__currentLoopData = $positionRankings ?? []; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $ranking): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
          <div class="col-sm-6 col-xl-4"><a href="<?php echo e(route('event-position-rankings.show', $ranking)); ?>" class="ranking-card text-decoration-none h-100" aria-label="View <?php echo e($ranking->title); ?>">
            <div class="ranking-card__top"><span class="ranking-card__icon" aria-hidden="true"><i class="ti ti-list-numbers"></i></span><span class="ranking-card__year"><?php echo e($ranking->year); ?></span></div>
            <h3 class="ranking-card__name h6 mb-0"><?php echo e($ranking->title); ?></h3><span class="ranking-card__action">View rankings <i class="ti ti-arrow-right" aria-hidden="true"></i></span>
          </a></div>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
      </div>
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
  </section>
</main>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('layouts/layoutMaster', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH D:\wamp64\www\ct\resources\views/frontend/ranking/index.blade.php ENDPATH**/ ?>