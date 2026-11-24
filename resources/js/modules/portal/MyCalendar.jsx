import React from 'react';
import { LeaveCalendar } from '../../components/shared';
import { t } from '@app/lib/translate';

export default function MyCalendar() {
    return (
        <LeaveCalendar
            fetchUrl="api/self/leave-requests"
            meetingFetchUrl="api/self/meetings"
            showEmployee={false}
            title="My Calendar"
            subtitle="View your leave days and upcoming meetings on the calendar."
        />
    );
}
