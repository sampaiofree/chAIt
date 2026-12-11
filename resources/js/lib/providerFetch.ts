/** Retry only explicit provider deferrals: the backend guarantees no send was accepted. */
export async function providerFetch(
    input: RequestInfo | URL,
    init?: RequestInit,
    attempt = 0,
): Promise<Response> {
    const response = await fetch(input, init);

    if ([429, 503].includes(response.status) && attempt < 2) {
        const body = await response
            .clone()
            .json()
            .catch(() => ({}));
        const seconds = Number(body.data?.retry_after);

        if (body.data?.status === 'deferred' && seconds >= 1 && seconds <= 3) {
            await new Promise((resolve) => setTimeout(resolve, seconds * 1000));

            return providerFetch(input, init, attempt + 1);
        }
    }

    return response;
}
