import type { PayloadField } from '@/lib/webhooks';
export type RegistrationSummary = {
    id: number;
    name: string;
    status: string;
    url: string;
};
export type RegistrationSnapshot = RegistrationSummary & {
    mappings: Record<string, (string | number)[]>;
    phone_parts: { text?: string; source_path?: (string | number)[] }[];
    condition: {
        source_path: (string | number)[];
        value: string | number | boolean;
    } | null;
    payload_fields: PayloadField[];
    sample_payload: string | null;
    capture_until: string | null;
    sample_received_at: string | null;
    smtp_configured: boolean;
    receipts: {
        id: number;
        status: string;
        error_code: string | null;
        errors: Record<string, string[]> | null;
        created_at: string;
        email: string | null;
        workspace_name: string | null;
        delivery: {
            id: number;
            status: string;
            attempts: number;
            available_at: string | null;
            last_error_code: string | null;
        } | null;
    }[];
};
export const registrationStates: Record<string, string> = {
    test: 'Teste',
    active: 'Ativo',
    inactive: 'Desativado',
    received: 'Recebido',
    created: 'Cadastro concluído',
    duplicate: 'Operação já concluída',
    ignored: 'Ignorado',
    captured: 'Recebido em teste',
    error: 'Erro',
    pending: 'Envio pendente',
    sending: 'Enviando',
    sent: 'E-mail enviado',
    failed: 'Falha de envio',
    superseded: 'Credencial substituída',
};
