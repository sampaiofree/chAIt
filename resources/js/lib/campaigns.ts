export const campaignStates: Record<string, string> = {
    scheduled: 'Agendada',
    queued: 'Na fila',
    waiting_window: 'Aguardando horário',
    running: 'Em execução',
    paused: 'Pausada',
    blocked: 'Bloqueada',
    completed: 'Concluída',
    cancelled: 'Cancelada',
};
export const recipientStates: Record<string, string> = {
    pending: 'Pendente',
    started: 'Fluxo iniciado',
    skipped: 'Ignorado',
    failed: 'Falha definitiva',
    cancelled: 'Cancelado',
};
export const campaignReasons: Record<string, string> = {
    activation_required: 'Ativação pendente de validação operacional',
    connection_unavailable: 'WhatsApp desconectado',
    flow_unavailable: 'Fluxo indisponível ou alterado',
    lead_removed: 'Lead removido',
    filters_changed: 'Não atende mais aos filtros',
    not_authorized: 'Sem autorização, descadastrado ou destino inválido',
    automation_paused: 'Automação pausada ou atendimento humano',
    active_flow: 'Já possui fluxo ativo',
    automation_blocked: 'Início bloqueado pelo executor',
    campaign_cancelled: 'Campanha cancelada',
    invalid_destination: 'Destino inválido',
    processing_error: 'Falha operacional. Retome para tentar novamente.',
};
