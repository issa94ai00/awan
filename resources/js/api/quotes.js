import api from './index';

export const quotesApi = {
    getAll(params) {
        return api.get('/quotes', { params });
    },

    getById(id) {
        return api.get(`/quotes/${id}`);
    },

    create(data) {
        return api.post('/quotes', data);
    },

    update(id, data) {
        return api.put(`/quotes/${id}`, data);
    },

    updateStatus(id, status) {
        return api.put(`/quotes/${id}/status`, { status });
    },

    delete(id) {
        return api.delete(`/quotes/${id}`);
    },

    convertToSalesOrder(id) {
        return api.post(`/quotes/${id}/convert-to-sales-order`);
    },

    createFromSalesOrder(orderId) {
        return api.post(`/sales-orders/${orderId}/convert-to-quote`);
    },

    duplicate(id) {
        return api.post(`/quotes/${id}/duplicate`);
    }
};
