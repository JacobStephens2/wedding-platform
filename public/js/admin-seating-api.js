function createSeatingApi(endpoint, csrfToken, showToast) {
    return async function request(data) {
        const response = await fetch(endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(data),
        });
        const result = await response.json();
        if (!response.ok || result.error) {
            showToast(result.error || 'Something went wrong.', 'error');
            return null;
        }
        return result;
    };
}
