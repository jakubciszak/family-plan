import React, { useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import teamService from '../services/teamService';
import SmsReminderRules from '../components/SmsReminderRules';
import CommunicationWorkflows from '../components/CommunicationWorkflows';
import {
    Button,
    Dialog,
    Icon,
    IconButton,
    Snackbar,
    TextField,
    CircularProgress,
} from '../components/md3';
import '../styles/TeamManagement.css';

const TeamManagement = ({ user, onMembershipChanged, onInspectMember }) => {
    const { t } = useTranslation();
    const [teams, setTeams] = useState([]);
    const [selectedTeam, setSelectedTeam] = useState(null);
    const [members, setMembers] = useState([]);
    const [invitations, setInvitations] = useState([]);
    const [pendingInvitations, setPendingInvitations] = useState([]);
    const [copiedInvitationId, setCopiedInvitationId] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [toast, setToast] = useState(null);
    const [showCreateForm, setShowCreateForm] = useState(false);
    const [showInviteForm, setShowInviteForm] = useState(false);
    const [memberToRemove, setMemberToRemove] = useState(null);
    const [smsTarget, setSmsTarget] = useState(null);
    const [smsText, setSmsText] = useState('');
    const [phoneText, setPhoneText] = useState('');
    const [smsError, setSmsError] = useState(null);
    const [smsBusy, setSmsBusy] = useState(false);

    const saveMissingPhone = async () => {
        if (smsBusy || !smsTarget?.member.canAddPhoneNumber || !phoneText.trim()) return;
        const { teamId, member } = smsTarget;
        setSmsBusy(true);
        setSmsError(null);
        const markSaved = () => {
            const patch = (item) => item.userId === member.userId ? { ...item, canAddPhoneNumber: false } : item;
            setMembers((items) => items.map(patch));
            setSmsTarget((target) => target ? { ...target, member: patch(target.member) } : target);
            setPhoneText('');
        };
        try {
            await teamService.addMemberPhone(teamId, member.userId, phoneText.trim());
            markSaved();
            setToast(t('memberPhone.saved'));
        } catch (error) {
            const code = error.response?.data?.error;
            if (code === 'phone_already_set') markSaved();
            setSmsError(t('memberPhone.errors.' + code, { defaultValue: t('memberPhone.errors.generic') }));
        } finally {
            setSmsBusy(false);
        }
    };

    const setGuardianSms = async (required) => {
        if (smsBusy || !smsTarget || typeof smsTarget.member.guardianSmsRequired !== 'boolean') return;
        const { teamId, member } = smsTarget;
        setSmsBusy(true);
        setSmsError(null);
        try {
            const result = await teamService.setGuardianSms(teamId, member.userId, required);
            const patch = (item) => item.userId === member.userId ? { ...item, guardianSmsRequired: result.required } : item;
            setMembers((items) => items.map(patch));
            setSmsTarget((target) => target ? { ...target, member: patch(target.member) } : target);
        } catch (error) {
            const code = error.response?.data?.error;
            setSmsError(t(code === 'missing_phone' ? 'manualSms.errors.missing_phone' : 'guardianSms.error'));
        } finally {
            setSmsBusy(false);
        }
    };

    const sendSms = async () => {
        if (smsBusy || !smsTarget || !smsText.trim()) return;
        setSmsBusy(true);
        setSmsError(null);
        try {
            await teamService.sendSms(smsTarget.teamId, smsTarget.member.userId, smsText.trim());
            setSmsTarget(null);
            setSmsText('');
            setToast(t('manualSms.accepted'));
        } catch (error) {
            const code = error.response?.data?.error;
            setSmsError(t('manualSms.errors.' + code, { defaultValue: t('manualSms.errors.sms_unconfirmed') }));
        } finally {
            setSmsBusy(false);
        }
    };

    const [teamName, setTeamName] = useState('');
    const [teamDescription, setTeamDescription] = useState('');
    const [inviteEmail, setInviteEmail] = useState('');
    const [inviteRole, setInviteRole] = useState('member');

    useEffect(() => {
        loadTeams();
        loadMyInvitations();
    }, []);

    useEffect(() => {
        if (selectedTeam) {
            loadTeamMembers(selectedTeam.id);
        }
    }, [selectedTeam]);

    const loadTeams = async () => {
        try {
            setLoading(true);
            const response = await teamService.getTeams();
            setTeams(response.teams || []);
            setError(null);
        } catch (err) {
            setError(t('teams.errorLoadingTeams'));
            console.error('Error loading teams:', err);
        } finally {
            setLoading(false);
        }
    };

    const loadTeamMembers = async (teamId) => {
        try {
            const response = await teamService.getTeamMembers(teamId);
            setMembers(response.members || []);
            setPendingInvitations(response.invitations || []);
        } catch (err) {
            console.error('Error loading team members:', err);
        }
    };

    const loadMyInvitations = async () => {
        try {
            const response = await teamService.getMyInvitations();
            setInvitations(response.invitations || []);
        } catch (err) {
            console.error('Error loading invitations:', err);
        }
    };

    const handleCreateTeam = async (e) => {
        e.preventDefault();
        try {
            await teamService.createTeam({ name: teamName, description: teamDescription });
            setTeamName('');
            setTeamDescription('');
            setShowCreateForm(false);
            loadTeams();
            onMembershipChanged?.();
        } catch (err) {
            setError(t('teams.errorCreatingTeam'));
            console.error('Error creating team:', err);
        }
    };

    const handleInviteMember = async (e) => {
        e.preventDefault();
        if (!selectedTeam) return;

        try {
            await teamService.inviteToTeam(selectedTeam.id, { email: inviteEmail, role: inviteRole });
            setInviteEmail('');
            setInviteRole('member');
            setShowInviteForm(false);
            setToast(t('teams.invitationSent'));
            loadTeamMembers(selectedTeam.id);
        } catch (err) {
            setError(t('teams.errorSendingInvitation'));
            console.error('Error inviting member:', err);
        }
    };

    const handleCopyInvitationLink = async (invitation) => {
        try {
            await navigator.clipboard.writeText(invitation.invitationUrl);
            setCopiedInvitationId(invitation.id);
            setTimeout(() => setCopiedInvitationId(null), 2000);
        } catch (err) {
            console.error('Error copying invitation link:', err);
        }
    };

    const handleAcceptInvitation = async (token) => {
        try {
            await teamService.acceptInvitation(token);
            loadMyInvitations();
            loadTeams();
            onMembershipChanged?.();
            setToast(t('teams.invitationAccepted'));
        } catch (err) {
            setError(t('teams.errorAcceptingInvitation'));
            console.error('Error accepting invitation:', err);
        }
    };

    const handleRemoveMember = async () => {
        if (!selectedTeam || !memberToRemove) return;

        try {
            await teamService.removeMember(selectedTeam.id, memberToRemove.userId);
            loadTeamMembers(selectedTeam.id);
        } catch (err) {
            setError(t('teams.errorRemovingMember'));
            console.error('Error removing member:', err);
        } finally {
            setMemberToRemove(null);
        }
    };

    const iAdministerThisTeam = selectedTeam?.role === 'admin'
        || members.some((entry) => entry.userId === user?.id && entry.role === 'admin');

    const roleLabel = (role) =>
        t(`teams.role${role.charAt(0).toUpperCase()}${role.slice(1)}`);

    if (loading) {
        return <CircularProgress label={t('common.loading')} />;
    }

    return (
        <div className="team-management">
            <h1>{t('teams.title')}</h1>

            {error && (
                <div className="error-message" role="alert">
                    <Icon name="error" size={20} />
                    <span>{error}</span>
                </div>
            )}

            {invitations.length > 0 && (
                <div className="invitations-section">
                    <h2>{t('teams.pendingInvitations')}</h2>
                    <div className="invitations-list">
                        {invitations.map((invitation) => (
                            <div key={invitation.id} className="invitation-card">
                                <p>{t('teams.invitationText', { role: roleLabel(invitation.role) })}</p>
                                <Button icon="check" onClick={() => handleAcceptInvitation(invitation.token)}>
                                    {t('teams.acceptInvitation')}
                                </Button>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            <div className="teams-section">
                <div className="teams-header">
                    <h2>{t('teams.myTeams')}</h2>
                    <Button
                        variant={showCreateForm ? 'text' : 'filled'}
                        icon={showCreateForm ? 'close' : 'add'}
                        onClick={() => setShowCreateForm(!showCreateForm)}
                    >
                        {showCreateForm ? t('common.cancel') : t('teams.createTeam')}
                    </Button>
                </div>

                {showCreateForm && (
                    <form onSubmit={handleCreateTeam} className="team-form">
                        <TextField
                            id="team-name"
                            type="text"
                            label={t('teams.teamName')}
                            value={teamName}
                            onChange={(e) => setTeamName(e.target.value)}
                            required
                            maxLength={255}
                        />
                        <TextField
                            as="textarea"
                            id="team-description"
                            label={t('teams.teamDescription')}
                            value={teamDescription}
                            onChange={(e) => setTeamDescription(e.target.value)}
                            rows={3}
                        />
                        <div className="form-actions">
                            <Button type="submit" tone="success" icon="check">
                                {t('teams.create')}
                            </Button>
                        </div>
                    </form>
                )}

                <div className="teams-list">
                    {teams.map((team) => (
                        <button
                            type="button"
                            key={team.id}
                            className={`team-card md-ripple-host ${selectedTeam?.id === team.id ? 'active' : ''}`}
                            aria-pressed={selectedTeam?.id === team.id}
                            onClick={() => setSelectedTeam(team)}
                        >
                            <span className="team-card__name">{team.name}</span>
                            {team.description && <span className="team-card__description">{team.description}</span>}
                        </button>
                    ))}
                </div>
            </div>

            {selectedTeam && (
                <div className="team-details">
                    <h2>{selectedTeam.name}</h2>

                    {iAdministerThisTeam && (
                        <div className="team-actions">
                            <Button
                                variant={showInviteForm ? 'text' : 'tonal'}
                                icon={showInviteForm ? 'close' : 'teamAdd'}
                                onClick={() => setShowInviteForm(!showInviteForm)}
                            >
                                {showInviteForm ? t('common.cancel') : t('teams.inviteMember')}
                            </Button>
                        </div>
                    )}

                    {iAdministerThisTeam && showInviteForm && (
                        <form onSubmit={handleInviteMember} className="invite-form">
                            <TextField
                                id="invite-email"
                                type="email"
                                label={t('teams.email')}
                                value={inviteEmail}
                                onChange={(e) => setInviteEmail(e.target.value)}
                                required
                            />
                            <TextField
                                as="select"
                                id="invite-role"
                                label={t('teams.role')}
                                value={inviteRole}
                                onChange={(e) => setInviteRole(e.target.value)}
                            >
                                <option value="member">{t('teams.roleMember')}</option>
                                <option value="admin">{t('teams.roleAdmin')}</option>
                            </TextField>
                            <div className="form-actions">
                                <Button type="submit" tone="success" icon="send">
                                    {t('teams.sendInvitation')}
                                </Button>
                            </div>
                        </form>
                    )}

                    {iAdministerThisTeam && <SmsReminderRules teamId={selectedTeam.id} key={selectedTeam.id} />}
                    {iAdministerThisTeam && <CommunicationWorkflows teamId={selectedTeam.id} key={'workflow-' + selectedTeam.id} />}

                    <h3>{t('teams.members')}</h3>
                    <div className="members-list">
                        {members.map((member) => (
                            <div key={member.id} className="member-card">
                                <span className="md-avatar" aria-hidden="true">
                                    {member.userName?.trim()?.charAt(0) || '?'}
                                </span>
                                <div className="member-info">
                                    {onInspectMember && iAdministerThisTeam && member.role !== 'admin' ? (
                                        <button
                                            type="button"
                                            className="leaderboard-link member-link"
                                            onClick={() => onInspectMember({ id: member.userId, name: member.userName })}
                                        >
                                            {member.userName}
                                        </button>
                                    ) : (
                                        <strong>{member.userName}</strong>
                                    )}
                                    <span className="member-email">{member.userEmail}</span>
                                    <span className={`member-role role-${member.role}`}>
                                        <Icon name={member.role === 'admin' ? 'admin' : 'person'} size={14} />
                                        {roleLabel(member.role)}
                                    </span>
                                </div>
                                {iAdministerThisTeam && (
                                    <Button variant="text" onClick={() => {
                                        setSmsText('');
                                        setPhoneText('');
                                        setSmsError(null);
                                        setSmsTarget({ teamId: selectedTeam.id, member });
                                    }}>{t('manualSms.open')}</Button>
                                )}
                                {iAdministerThisTeam && member.role !== 'admin' && (
                                    <Button
                                        variant="text"
                                        tone="danger"
                                        icon="personRemove"
                                        onClick={() => setMemberToRemove(member)}
                                    >
                                        {t('teams.remove')}
                                    </Button>
                                )}
                            </div>
                        ))}
                    </div>

                    {pendingInvitations.length > 0 && (
                        <>
                            <h3>{t('teams.pendingInvitations')}</h3>
                            <p className="pending-invitations-hint">{t('teams.pendingInvitationsHint')}</p>
                            <div className="members-list">
                                {pendingInvitations.map((invitation) => (
                                    <div key={invitation.id} className="member-card invitation-card">
                                        <span className="md-avatar" aria-hidden="true">
                                            <Icon name="mail" size={20} />
                                        </span>
                                        <div className="member-info">
                                            <strong>{invitation.email}</strong>
                                            <span className={`member-role role-${invitation.role}`}>
                                                <Icon name={invitation.role === 'admin' ? 'admin' : 'person'} size={14} />
                                                {roleLabel(invitation.role)}
                                            </span>
                                            <span className="invitation-status">
                                                {invitation.accountExists
                                                    ? t('teams.invitationAwaitingAcceptance')
                                                    : t('teams.invitationNeedsRegistration')}
                                            </span>
                                        </div>
                                        {invitation.invitationUrl && (
                                            <div className="invitation-link">
                                                <input
                                                    type="text"
                                                    readOnly
                                                    value={invitation.invitationUrl}
                                                    onFocus={(e) => e.target.select()}
                                                    className="invitation-link-input"
                                                    aria-label={t('teams.copyLink')}
                                                />
                                                <IconButton
                                                    icon={copiedInvitationId === invitation.id ? 'check' : 'copy'}
                                                    variant="tonal"
                                                    label={copiedInvitationId === invitation.id
                                                        ? t('teams.linkCopied')
                                                        : t('teams.copyLink')}
                                                    onClick={() => handleCopyInvitationLink(invitation)}
                                                />
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </div>
            )}

            <Dialog
                open={!!memberToRemove}
                onClose={() => setMemberToRemove(null)}
                headline={t('teams.confirmRemoveMember')}
                actions={
                    <>
                        <Button variant="text" onClick={() => setMemberToRemove(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button tone="danger" icon="personRemove" onClick={handleRemoveMember}>
                            {t('teams.remove')}
                        </Button>
                    </>
                }
            >
                <p>{memberToRemove?.userName}</p>
            </Dialog>

            <Dialog
                open={Boolean(smsTarget)}
                onClose={() => !smsBusy && setSmsTarget(null)}
                headline={t('manualSms.title', { name: smsTarget?.member.userName })}
                actions={<>
                    <Button disabled={smsBusy} onClick={() => setSmsTarget(null)}>{t('common.cancel')}</Button>
                    <Button disabled={smsBusy || !smsText.trim()} onClick={sendSms}>{t('manualSms.send')}</Button>
                </>}
            >
                {smsTarget?.member.canAddPhoneNumber && (
                    <div>
                        <label htmlFor="member-phone-number">{t('memberPhone.label')}</label>
                        <input id="member-phone-number" type="tel" autoComplete="off" maxLength={40}
                            value={phoneText} disabled={smsBusy} onChange={(event) => setPhoneText(event.target.value)} />
                        <Button disabled={smsBusy || !phoneText.trim()} onClick={saveMissingPhone}>{t('memberPhone.save')}</Button>
                        <p>{t('memberPhone.hint')}</p>
                    </div>
                )}
                {typeof smsTarget?.member.guardianSmsRequired === 'boolean' && (
                    <div>
                        <label>
                            <input type="checkbox" checked={smsTarget.member.guardianSmsRequired} disabled={smsBusy}
                                onChange={(event) => void setGuardianSms(event.target.checked)} />
                            {t('guardianSms.required')}
                        </label>
                        <p>{t('guardianSms.hint')}</p>
                    </div>
                )}
                <label htmlFor="manual-sms-text">{t('manualSms.message')}</label>
                <textarea id="manual-sms-text" maxLength={160} value={smsText} disabled={smsBusy}
                    onChange={(event) => setSmsText(event.target.value)} />
                {smsError && <p role="alert">{smsError}</p>}
            </Dialog>

            <Snackbar message={toast} onDismiss={() => setToast(null)} />
        </div>
    );
};

export default TeamManagement;
