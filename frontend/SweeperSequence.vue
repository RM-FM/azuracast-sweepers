<template>
    <fieldset class="sweepers-sequence form-group mb-0">
        <legend class="form-label">Playlist order</legend>
        <div class="form-check form-check-inline">
            <input :id="'sweepers-order-shared-' + id" class="form-check-input" type="radio" :name="'sweepers-order-' + id" :checked="!steps.length" @change="emit('update:steps', [])">
            <label class="form-check-label" :for="'sweepers-order-shared-' + id">Shared rotation</label>
        </div>
        <div class="form-check form-check-inline">
            <input :id="'sweepers-order-sequence-' + id" class="form-check-input" type="radio" :name="'sweepers-order-' + id" :checked="steps.length > 0" @change="emit('update:steps', syncSteps([], playlistIds))">
            <label class="form-check-label" :for="'sweepers-order-sequence-' + id">Sequence</label>
        </div>
        <div class="form-text">Shared rotation plays the sweeper heard longest ago from all playlists. Sequence lets the playlists take turns in the order below.</div>
        <template v-if="steps.length">
            <ol class="list-group mt-3 mb-2">
                <li v-for="(step, index) in steps" :key="index" class="list-group-item d-flex flex-wrap align-items-center gap-2" :data-sequence-step="index">
                    <input :id="'sweepers-step-' + id + '-' + index" :value="step.count" class="form-control form-control-sm sweepers-sequence-count" type="number" min="1" :max="MAX_COUNT" step="1" required :aria-label="'Sweepers in a row from ' + name(step.playlist_id) + ', step ' + (index + 1)" @input="setCount(index, $event.target.value)">
                    <span aria-hidden="true">×</span>
                    <span class="sweepers-sequence-name">{{ name(step.playlist_id) }}</span>
                    <span class="d-flex gap-2 ms-auto">
                        <button type="button" class="btn btn-sm btn-secondary" :disabled="index === 0" :aria-label="'Move step ' + (index + 1) + ' up'" @click="move(index, -1)"><Icon name="arrowUp" /></button>
                        <button type="button" class="btn btn-sm btn-secondary" :disabled="index === steps.length - 1" :aria-label="'Move step ' + (index + 1) + ' down'" @click="move(index, 1)"><Icon name="arrowDown" /></button>
                        <button type="button" class="btn btn-sm btn-danger" :disabled="isOnlyStep(step)" :title="isOnlyStep(step) ? 'Remove the playlist from the sweeper pool instead.' : null" :aria-label="'Remove step ' + (index + 1)" @click="remove(index)"><Icon name="delete" /></button>
                    </span>
                </li>
            </ol>
            <div v-if="steps.length < MAX_STEPS" class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="small">Add another turn:</span>
                <button v-for="playlistId in playlistIds" :key="playlistId" type="button" class="btn btn-sm btn-primary" :aria-label="'Add a turn for ' + name(playlistId)" @click="add(playlistId)"><Icon name="add" /><span>{{ name(playlistId) }}</span></button>
            </div>
            <div class="form-text" data-sequence-preview>One round: {{ preview }}</div>
            <div class="form-text">If a playlist has no sweeper that fits or may play yet, another one fills in and the playlist stays next. Turns of playlists outside their schedule are skipped.</div>
            <div v-if="warnings.empty.length" class="alert alert-warning mt-2 mb-0" role="note" data-sequence-warning="empty">No sweepers in {{ names(warnings.empty) }}. Other playlists fill in for these turns.</div>
            <div v-if="warnings.tooSmall.length" class="alert alert-warning mt-2 mb-0" role="note" data-sequence-warning="repeat">Not enough sweepers in {{ names(warnings.tooSmall) }} to keep this order with <strong>Other sweepers before a repeat</strong> at {{ gap }}. Turns wait until a repeat is allowed. Add sweepers, lower that setting or give other playlists more turns.</div>
        </template>
    </fieldset>
</template>

<script setup>
import { computed, watch } from "vue";
import Icon from "./Icon.vue";
import { MAX_COUNT, MAX_STEPS, sequenceWarnings, syncSteps, turnsOf } from "./sequence.js";

const props = defineProps({
    id: { type: String, required: true },
    steps: { type: Array, required: true },
    playlistIds: { type: Array, required: true },
    playlists: { type: Array, required: true },
    label: { type: Function, required: true },
    gap: { type: Number, default: 0 },
});
const emit = defineEmits(["update:steps"]);
const PREVIEW_TURNS = 12;
const preview = computed(() => {
    const turns = turnsOf(props.steps);
    return [...turns.slice(0, PREVIEW_TURNS).map(name), ...(turns.length > PREVIEW_TURNS ? ["…"] : [])].join(" → ");
});
const warnings = computed(() => sequenceWarnings(props.steps, props.playlists, props.gap));

watch(() => props.playlistIds.join(","), () => {
    if (props.steps.length) emit("update:steps", syncSteps(props.steps, props.playlistIds));
}, { flush: "sync" });

function name(id) {
    const playlist = props.playlists.find((item) => item.id === id);
    return playlist ? props.label(playlist) : `Unavailable playlist (ID ${id})`;
}

function names(ids) {
    return ids.map(name).join(", ");
}

function isOnlyStep(step) {
    return props.steps.filter((item) => item.playlist_id === step.playlist_id).length === 1;
}

function setCount(index, value) {
    emit("update:steps", props.steps.map((step, position) => position === index
        ? { ...step, count: value === "" ? "" : Number(value) } : step));
}

function move(index, offset) {
    const steps = [...props.steps];
    steps.splice(index + offset, 0, ...steps.splice(index, 1));
    emit("update:steps", steps);
}

function remove(index) {
    emit("update:steps", props.steps.filter((step, position) => position !== index));
}

function add(playlistId) {
    emit("update:steps", [...props.steps, { playlist_id: playlistId, count: 1 }]);
}
</script>
