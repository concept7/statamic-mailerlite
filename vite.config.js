import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

/**
 * Addon CP Vite config.
 *
 * The `statamicExternals` plugin (inlined from @statamic/cms/vite-plugin/externals.js)
 * rewrites `import ... from 'vue'` to consume `window.Vue` at runtime — Statamic's
 * Vue instance. Without it, our bundle ships its own Vue runtime and reactive state
 * created by our `ref()` isn't tracked by Statamic's renderer (v-model and updates
 * silently break — no console error, just "input doesn't update anything").
 *
 * The Vue exports list is the public Vue 3 API surface — kept in sync with what
 * Statamic exposes via window.Vue at vendor/statamic/cms/resources/js/index.js:17.
 *
 * Output lands in public/build/. `php artisan vendor:publish --provider=...` copies
 * it to host's public/vendor/statamic-mailerlite/build/ where Statamic's
 * AddonServiceProvider::registerVite() expects to find manifest.json.
 */
function statamicExternals () {
  const RESOLVED = '\0vue-external';
  const VUE_EXPORTS = [
    'Comment','EffectScope','Fragment','KeepAlive','ReactiveEffect','Static','Suspense',
    'Teleport','Text','Transition','TransitionGroup','VueElement','assertNumber',
    'callWithAsyncErrorHandling','callWithErrorHandling','camelize','capitalize',
    'cloneVNode','compatUtils','compile','computed','createApp','createBaseVNode',
    'createBlock','createCommentVNode','createElementBlock','createElementVNode',
    'createHydrationRenderer','createPropsRestProxy','createRenderer','createSSRApp',
    'createSlots','createStaticVNode','createTextVNode','createVNode','customRef',
    'defineAsyncComponent','defineComponent','defineCustomElement','defineEmits',
    'defineExpose','defineModel','defineOptions','defineProps','defineSSRCustomElement',
    'defineSlots','devtools','effect','effectScope','getCurrentInstance','getCurrentScope',
    'getTransitionRawChildren','guardReactiveProps','h','handleError','hasInjectionContext',
    'hydrate','hydrateOnIdle','hydrateOnInteraction','hydrateOnMediaQuery','hydrateOnVisible',
    'initCustomFormatter','initDirectivesForSSR','inject','isMemoSame','isProxy','isReactive',
    'isReadonly','isRef','isRuntimeOnly','isShallow','isVNode','markRaw','mergeDefaults',
    'mergeModels','mergeProps','nextTick','normalizeClass','normalizeProps','normalizeStyle',
    'onActivated','onBeforeMount','onBeforeUnmount','onBeforeUpdate','onDeactivated',
    'onErrorCaptured','onMounted','onRenderTracked','onRenderTriggered','onScopeDispose',
    'onServerPrefetch','onUnmounted','onUpdated','onWatcherCleanup','openBlock','popScopeId',
    'provide','proxyRefs','pushScopeId','queuePostFlushCb','reactive','readonly','ref',
    'registerRuntimeCompiler','render','renderList','renderSlot','resolveComponent',
    'resolveDirective','resolveDynamicComponent','resolveFilter','resolveTransitionHooks',
    'setBlockTracking','setDevtoolsHook','setTransitionHooks','shallowReactive','shallowReadonly',
    'shallowRef','ssrContextKey','ssrUtils','stop','toDisplayString','toHandlerKey','toHandlers',
    'toRaw','toRef','toRefs','toValue','transformVNodeArgs','triggerRef','unref','useAttrs',
    'useCssModule','useCssVars','useHost','useId','useModel','useShadowRoot','useSSRContext',
    'useSlots','useTemplateRef','useTransitionState','vModelCheckbox','vModelDynamic',
    'vModelRadio','vModelSelect','vModelText','vShow','version','warn','watch','watchEffect',
    'watchPostEffect','watchSyncEffect','withAsyncContext','withCtx','withDefaults',
    'withDirectives','withKeys','withMemo','withModifiers','withScopeId',
  ];

  return {
    name: 'statamic-vue-externals',
    enforce: 'pre',
    resolveId (id) {
      if (id === 'vue') return RESOLVED;
      return null;
    },
    load (id) {
      if (id !== RESOLVED) return null;
      return `
        const Vue = window.Vue;
        export default Vue;
        export const { ${VUE_EXPORTS.join(', ')} } = Vue;
      `;
    },
  };
}

export default defineConfig({
  plugins: [statamicExternals(), vue()],
  publicDir: false,
  build: {
    manifest: 'manifest.json',
    outDir: 'public/build',
    rollupOptions: {
      input: 'resources/js/cp/index.js',
    },
  },
});
