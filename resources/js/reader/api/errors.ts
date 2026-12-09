export class ApiError extends Error {
    /**
     * @param serverMessage the `message` of a JSON error response (already
     *                      translated by the server), if there was one
     */
    constructor(
        public readonly status: number,
        public readonly serverMessage: string | null = null,
    ) {
        super(`API request failed with status ${status}`);
    }
}
