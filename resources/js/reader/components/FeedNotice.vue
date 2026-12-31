<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { formatDate } from '../lib/time';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

/** Above a feed's list: it cannot be fetched any more, or has run dry. */
const props = defineProps<{ feedId: number }>();

const navigation = useNavigationStore();
const sync = useSyncStore();
const ui = useUiStore();

const subscription = computed(() =>
    navigation.subscriptionForFeed(props.feedId),
);
const problem = computed(() =>
    subscription.value ? navigation.deliveryProblem(subscription.value) : null,
);

const message = computed(() => {
    const since = problem.value?.since;

    if (problem.value?.state === 'failing') {
        return since
            ? trans('This feed has not been reachable since :date.', {
                  date: formatDate(since),
              })
            : trans('This feed has never been reachable.');
    }

    return since
        ? trans('This feed has brought nothing new since :date.', {
              date: formatDate(since),
          })
        : trans('This feed has no recent articles.');
});

/** The website finds the feed's new address; its title finds other sources. */
function findReplacement(): void {
    const { site_url, title } = subscription.value ?? {};

    ui.openAddFeed(
        // With these characters the server takes a title for an address (FeedSearch::isSearchTerm).
        site_url ?? (title ?? '').replace(/[\s/?:@.]+/g, ' ').trim(),
    );
}
</script>

<template>
    <div
        v-if="problem"
        class="mx-4 my-3 rounded-lg border border-border p-3 text-sm"
        role="status"
    >
        <p class="flex gap-2">
            <TriangleAlert
                class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-500"
            />
            <span>
                {{ message }}
                {{ $t('Its address may have changed.') }}
            </span>
        </p>
        <div class="mt-2 flex flex-wrap gap-2 pl-6">
            <Button
                size="sm"
                variant="outline"
                :disabled="!sync.online"
                @click="findReplacement"
            >
                {{ $t('Look for a new address') }}
            </Button>
            <Button
                size="sm"
                variant="ghost"
                @click="ui.dismissFeedProblem(feedId, problem)"
            >
                {{ $t('Hide notice') }}
            </Button>
        </div>
    </div>
</template>
