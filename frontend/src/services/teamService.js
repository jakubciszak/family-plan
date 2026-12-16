import apiClient from './apiClient';

let teamsInFlight = null;

const teamService = {
    // Get all teams for current user
    getTeams() {
        if (!teamsInFlight) {
            teamsInFlight = apiClient.get('/api/teams').finally(() => {
                teamsInFlight = null;
            });
        }

        return teamsInFlight;
    },

    // Create a new team
    async createTeam(teamData) {
        return await apiClient.post('/api/teams', teamData);
    },

    // Update team
    async updateTeam(teamId, teamData) {
        return await apiClient.put(`/api/teams/${teamId}`, teamData);
    },

    // Get team members
    async getTeamMembers(teamId) {
        return await apiClient.get(`/api/teams/${teamId}/members`);
    },

    addMemberPhone(teamId, userId, phoneNumber) {
        return apiClient.put('/api/teams/' + teamId + '/members/' + userId + '/phone-number', { phoneNumber });
    },

    setGuardianSms(teamId, userId, required) {
        return apiClient.put('/api/teams/' + teamId + '/members/' + userId + '/guardian-sms', { required });
    },

    // Invite user to team
    async inviteToTeam(teamId, inviteData) {
        return await apiClient.post(`/api/teams/${teamId}/invite`, inviteData);
    },

    sendSms(teamId, userId, message) {
        return apiClient.post(`/api/teams/${teamId}/members/${userId}/sms`, { message });
    },

    // Remove member from team
    async removeMember(teamId, userId) {
        return await apiClient.delete(`/api/teams/${teamId}/members/${userId}`);
    },

    // Get user invitations
    async getMyInvitations() {
        return await apiClient.get('/api/teams/invitations');
    },

    // Read the address a pending invitation was issued to
    async getInvitation(token) {
        return await apiClient.get(`/api/teams/invitations/${encodeURIComponent(token)}`);
    },

    // Accept invitation
    async acceptInvitation(token) {
        return await apiClient.post(`/api/teams/invitations/${token}/accept`);
    }
};

export default teamService;
