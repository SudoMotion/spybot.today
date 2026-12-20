/**
 * Admin Panel WebSocket Live Feed Client
 * --------------------------------------
 * Connects to ws://<host>:8001/?role=admin
 * Real-time event receiver with auto-reconnection and seamless fallback.
 */

(function(window) {
    'use strict';

    class AdminWsLiveFeed {
        constructor() {
            this.socket = null;
            this.connected = false;
            this.reconnectTimer = null;
            this.reconnectDelay = 2000;
            this.handlers = {};
            this.init();
        }

        getWsUrl() {
            const loc = window.location;
            const protocol = (loc.protocol === 'https:') ? 'wss:' : 'ws:';
            if (loc.hostname === 'localhost' || loc.hostname === '127.0.0.1') {
                return `${protocol}//${loc.hostname}:8001/?role=admin`;
            }
            return `${protocol}//${loc.host}/ws?role=admin`;
        }

        init() {
            try {
                const url = this.getWsUrl();
                this.socket = new WebSocket(url);

                this.socket.onopen = () => {
                    this.connected = true;
                    this.reconnectDelay = 2000;
                    console.log('[WS LIVE] Connected to WebSocket Gateway at ' + url);
                    this.trigger('connect', { status: 'connected' });
                };

                this.socket.onmessage = (e) => {
                    try {
                        const msg = JSON.parse(e.data);
                        if (msg.type === 'event' && msg.event) {
                            this.trigger(msg.event, msg);
                            this.trigger('*', msg);
                        } else if (msg.type === 'admin_ack') {
                            console.log('[WS LIVE] Admin feed authenticated. Online devices:', msg.online_devices);
                            this.trigger('ready', msg);
                        }
                    } catch (err) {
                        // ignore malformed payloads
                    }
                };

                this.socket.onclose = () => {
                    this.connected = false;
                    this.scheduleReconnect();
                };

                this.socket.onerror = () => {
                    // Suppress noisy logs on tunnel port mismatches
                };
            } catch (err) {
                this.scheduleReconnect();
            }
        }

        scheduleReconnect() {
            if (this.reconnectTimer) clearTimeout(this.reconnectTimer);
            this.reconnectTimer = setTimeout(() => {
                this.reconnectDelay = Math.min(this.reconnectDelay * 1.5, 10000);
                this.init();
            }, this.reconnectDelay);
        }

        on(event, callback) {
            if (!this.handlers[event]) this.handlers[event] = [];
            this.handlers[event].push(callback);
            return this;
        }

        off(event, callback) {
            if (!this.handlers[event]) return this;
            if (!callback) {
                delete this.handlers[event];
            } else {
                this.handlers[event] = this.handlers[event].filter(fn => fn !== callback);
            }
            return this;
        }

        trigger(event, data) {
            if (this.handlers[event]) {
                this.handlers[event].forEach(fn => {
                    try { fn(data); } catch (e) { console.error('[WS LIVE HANDLER ERROR]', e); }
                });
            }
        }
    }

    window.adminWs = new AdminWsLiveFeed();
})(window);
