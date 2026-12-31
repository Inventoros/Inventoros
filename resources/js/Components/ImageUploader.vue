<script setup>
import { ref, computed } from 'vue';

import { useI18n } from 'vue-i18n';
import { formatNumber } from '@/lib/money';
const props = defineProps({
    modelValue: {
        type: Array,
        default: () => []
    },
    maxImages: {
        type: Number,
        default: 5
    },
    maxSizeInMB: {
        type: Number,
        default: 5
    }
});


const { t } = useI18n();
const emit = defineEmits(['update:modelValue']);

const images = ref([...props.modelValue]);
const isDragging = ref(false);
const fileInput = ref(null);
const error = ref('');

const canAddMore = computed(() => images.value.length < props.maxImages);

const handleFiles = (files) => {
    error.value = '';
    
    const filesArray = Array.from(files);
    const remainingSlots = props.maxImages - images.value.length;
    
    if (filesArray.length > remainingSlots) {
        error.value = t('components.imageUploader.canAddMore', { count: remainingSlots }, remainingSlots);
        return;
    }

    filesArray.forEach(file => {
        // Validate file type
        if (!file.type.startsWith('image/')) {
            error.value = t('components.imageUploader.onlyImages');
            return;
        }

        // Validate file size
        if (file.size > props.maxSizeInMB * 1024 * 1024) {
            error.value = t('components.imageUploader.tooLarge', { size: props.maxSizeInMB });
            return;
        }

        // Create preview
        const reader = new FileReader();
        reader.onload = (e) => {
            images.value.push({
                file: file,
                preview: e.target.result,
                name: file.name,
                size: file.size
            });
            emit('update:modelValue', images.value);
        };
        reader.readAsDataURL(file);
    });
};

const handleDrop = (e) => {
    isDragging.value = false;
    handleFiles(e.dataTransfer.files);
};

const handleFileSelect = (e) => {
    handleFiles(e.target.files);
    // Reset input so same file can be selected again
    e.target.value = '';
};

const removeImage = (index) => {
    images.value.splice(index, 1);
    emit('update:modelValue', images.value);
};

const moveImage = (fromIndex, toIndex) => {
    const item = images.value.splice(fromIndex, 1)[0];
    images.value.splice(toIndex, 0, item);
    emit('update:modelValue', images.value);
};

const formatFileSize = (bytes) => {
    if (bytes < 1024) return formatNumber(bytes) + ' B';
    if (bytes < 1024 * 1024) return formatNumber(bytes / 1024, { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' KB';
    return formatNumber(bytes / (1024 * 1024), { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' MB';
};
</script>

<template>
    <div class="space-y-4">
        <!-- Upload Area -->
        <div
            v-if="canAddMore"
            @drop.prevent="handleDrop"
            @dragover.prevent="isDragging = true"
            @dragleave.prevent="isDragging = false"
            :class="[
                'border-2 border-dashed rounded-lg p-6 text-center transition cursor-pointer ds-focus-ring',
                isDragging
                    ? 'border-brand bg-brand/10'
                    : 'border-gray-300 dark:border-border-subtle bg-gray-50 dark:bg-surface-canvas hover:border-brand'
            ]"
            role="button"
            tabindex="0"
            @click="fileInput?.click()"
            @keydown.enter.prevent="fileInput?.click()"
            @keydown.space.prevent="fileInput?.click()"
        >
            <input
                ref="fileInput"
                type="file"
                accept="image/*"
                multiple
                @change="handleFileSelect"
                class="hidden"
            />

            <svg class="w-12 h-12 mx-auto mb-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>

            <p class="text-gray-600 dark:text-gray-300 mb-2">
                {{ t('components.imageUploader.dragDrop') }}
            </p>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ t('components.imageUploader.maxImages', { max: maxImages, size: maxSizeInMB }) }} ({{ images.length }}/{{ maxImages }})
            </p>
        </div>

        <!-- Error Message -->
        <div v-if="error" class="p-3 bg-red-900/20 border border-red-800 rounded-lg text-red-400 text-sm">
            {{ error }}
        </div>

        <!-- Image Grid -->
        <div v-if="images.length > 0" class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4">
            <div
                v-for="(image, index) in images"
                :key="index"
                class="relative group bg-white dark:bg-surface-raised rounded-lg border-2 border-gray-200 dark:border-border-subtle overflow-hidden"
            >
                <!-- Image Preview -->
                <div class="aspect-square relative">
                    <img
                        :src="image.preview || image.url"
                        :alt="image.name"
                        class="w-full h-full object-cover"
                    />
                    
                    <!-- Primary Badge -->
                    <div v-if="index === 0" class="absolute top-2 start-2 px-2 py-1 bg-brand-solid text-brand-solid-foreground text-xs font-semibold rounded">
                        {{ t('common.primary') }}
                    </div>

                    <!-- Overlay on hover -->
                    <div class="absolute inset-0 bg-black/0 group-hover:bg-black/50 focus-within:bg-black/50 transition flex items-center justify-center gap-2 opacity-0 group-hover:opacity-100 focus-within:opacity-100">
                        <!-- Move Left -->
                        <button
                            v-if="index > 0"
                            @click="moveImage(index, index - 1)"
                            type="button"
                            class="p-2 bg-white dark:bg-surface-raised rounded-full hover:bg-gray-100 dark:hover:bg-surface-canvas transition"
                            :title="t('components.imageUploader.moveLeft')"
                        >
                            <svg class="w-5 h-5 text-gray-900 dark:text-gray-100" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                            </svg>
                        </button>

                        <!-- Remove -->
                        <button
                            @click="removeImage(index)"
                            type="button"
                            class="p-2 bg-red-600 rounded-full hover:bg-red-700 transition"
                            :title="t('components.imageUploader.remove')"
                        >
                            <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                            </svg>
                        </button>

                        <!-- Move Right -->
                        <button
                            v-if="index < images.length - 1"
                            @click="moveImage(index, index + 1)"
                            type="button"
                            class="p-2 bg-white dark:bg-surface-raised rounded-full hover:bg-gray-100 dark:hover:bg-surface-canvas transition"
                            :title="t('components.imageUploader.moveRight')"
                        >
                            <svg class="w-5 h-5 text-gray-900 dark:text-gray-100" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                            </svg>
                        </button>
                    </div>
                </div>

                <!-- Image Info -->
                <div class="p-2 bg-gray-50 dark:bg-surface-canvas">
                    <p class="text-xs text-gray-600 dark:text-gray-400 truncate" :title="image.name">
                        {{ image.name }}
                    </p>
                    <p class="text-xs text-gray-500 dark:text-gray-500">
                        {{ formatFileSize(image.size) }}
                    </p>
                </div>
            </div>
        </div>

        <!-- Instructions -->
        <div v-if="images.length === 0" class="text-center p-4 bg-gray-50 dark:bg-surface-canvas rounded-lg">
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ t('components.imageUploader.noImagesHint') }}
            </p>
        </div>
    </div>
</template>
