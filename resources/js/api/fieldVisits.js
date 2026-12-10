import api from './index';

export const fieldVisitsApi = {
    /** Visits across reps for a date range (admin report). */
    list(params = {}) {
        return api.get('/admin/field/visits', { params });
    },
};
