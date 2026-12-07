<?php if (isset($component)) { $__componentOriginalbe486b4b2948917b8d6df3788e886b6d = $component; } ?>
<?php if (isset($attributes)) { $__attributesOriginalbe486b4b2948917b8d6df3788e886b6d = $attributes; } ?>
<?php $component = Illuminate\View\AnonymousComponent::resolve(['view' => 'components.ctr-badge','data' => ['size' => 'inline','class' => 'badge player-rating-badge ms-1','score' => 98.7,'local' => $local,'suggested' => $suggested,'stage' => $stage,'title' => '__CTR_TITLE__']] + (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag ? $attributes->all() : [])); ?>
<?php $component->withName('ctr-badge'); ?>
<?php if ($component->shouldRender()): ?>
<?php $__env->startComponent($component->resolveView(), $component->data()); ?>
<?php if (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag): ?>
<?php $attributes = $attributes->except(\Illuminate\View\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php $component->withAttributes(['size' => 'inline','class' => 'badge player-rating-badge ms-1','score' => 98.7,'local' => \Illuminate\View\Compilers\BladeCompiler::sanitizeComponentAttribute($local),'suggested' => \Illuminate\View\Compilers\BladeCompiler::sanitizeComponentAttribute($suggested),'stage' => \Illuminate\View\Compilers\BladeCompiler::sanitizeComponentAttribute($stage),'title' => '__CTR_TITLE__']); ?>
<?php echo $__env->renderComponent(); ?>
<?php endif; ?>
<?php if (isset($__attributesOriginalbe486b4b2948917b8d6df3788e886b6d)): ?>
<?php $attributes = $__attributesOriginalbe486b4b2948917b8d6df3788e886b6d; ?>
<?php unset($__attributesOriginalbe486b4b2948917b8d6df3788e886b6d); ?>
<?php endif; ?>
<?php if (isset($__componentOriginalbe486b4b2948917b8d6df3788e886b6d)): ?>
<?php $component = $__componentOriginalbe486b4b2948917b8d6df3788e886b6d; ?>
<?php unset($__componentOriginalbe486b4b2948917b8d6df3788e886b6d); ?>
<?php endif; ?><?php /**PATH D:\wamp64\www\ct\storage\framework\testing-views-both-fixes/baba5f1e478b5cfa1022f5f376fedc68.blade.php ENDPATH**/ ?>