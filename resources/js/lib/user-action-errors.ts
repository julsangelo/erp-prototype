export function userActionErrors(
    action: 'create' | 'update' | 'delete',
    showError: (message: string) => void,
) {
    return {
        onHttpException({ data }: { data: unknown }) {
            const message =
                typeof data === 'object' &&
                data !== null &&
                'userActionError' in data &&
                typeof data.userActionError === 'string'
                    ? data.userActionError
                    : 'Could not ' +
                      action +
                      ' the user. Refresh the directory to check the result before trying again.';

            showError(message);
            return false;
        },
        onNetworkError() {
            showError(
                'The connection was interrupted. Check the directory before submitting this change again.',
            );
            return false;
        },
    };
}
