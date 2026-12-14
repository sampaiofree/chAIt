import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const pending = ref<boolean | null>(null);
const saving = ref(false);
const error = ref('');
const mask = '+•• (••) •••••-••••';

export function usePrivacy() {
    const page = usePage();
    const enabled = computed(
        () => pending.value ?? page.props.hidePhoneNumbers === true,
    );
    function phone(value?: string | null, fallback = 'WhatsApp não informado') {
        return value ? (enabled.value ? mask : value) : fallback;
    }
    function name(value?: string | null, fallback = 'Sem nome') {
        if (!value) {
            return fallback;
        }

        return enabled.value
            ? value.replace(/\+?\d[\d\s().-]{6,}\d/g, mask)
            : value;
    }
    function setEnabled(value: boolean) {
        if (saving.value) {
            return;
        }

        pending.value = value;
        saving.value = true;
        error.value = '';
        router.patch(
            '/settings/privacy',
            { hide_phone_numbers: value },
            {
                preserveScroll: true,
                preserveState: true,
                onError: () => {
                    error.value = 'Não foi possível salvar sua preferência.';
                },
                onFinish: () => {
                    pending.value = null;
                    saving.value = false;
                },
            },
        );
    }

    return { enabled, saving, error, phone, name, setEnabled };
}
